# External Clients, Connectors, And Bridges

Agents API provides the generic substrate that lets external conversation
surfaces talk to WordPress agents without every consumer rebuilding the same
transport, session, and delivery primitives.

This document describes the boundary. It is intentionally architectural: it
connects `WP_Agent_Connector`, bridge primitives, session mapping, webhook safety,
and Connectors metadata without committing to a full REST implementation in this
slice.

## Why This Belongs In Agents API

External clients are a common agent runtime requirement. Users should be able to
talk to WordPress agents from surfaces such as Telegram, Slack, Discord,
WhatsApp, SMS, email, Matrix, CLI relays, browser extensions, and mobile apps.

Those integrations repeat the same infrastructure:

```text
external event
-> authenticate or verify the caller
-> normalize the inbound message
-> ignore self/noise events
-> map external conversation to agent session
-> run the chat ability
-> deliver assistant output
-> suppress duplicates and recover from delivery failures
```

Agents API owns the shape and shared infrastructure. Product plugins and
connector plugins should own platform details, product policy, and UI.

## Two Integration Shapes

There are two recurring ways to connect an external conversation surface.

### Direct Connectors

A direct connector is a WordPress plugin that receives the platform webhook and
sends the response back to the platform.

```text
Telegram / Slack / Discord / WhatsApp webhook
-> WordPress REST endpoint
-> WP_Agent_Connector subclass
-> chat ability
-> platform send API
```

`AgentsAPI\AI\Connectors\WP_Agent_Connector` is the base class for this shape. It
owns the portable loop:

```text
validate
-> extract message
-> look up session_id
-> run chat ability
-> persist returned session_id
-> extract assistant replies
-> send responses
-> lifecycle hooks
```

By default, connectors dispatch to the canonical `agents/chat` ability. Consumer
runtimes register a handler for that ability instead of asking every connector to
target a runtime-specific ability slug.

Concrete connector plugins still own platform-specific details such as Slack event
verification, Discord payload parsing, Telegram API calls, WhatsApp Graph API
settings, or local CLI process management.

### Remote Bridges

A remote bridge is an external daemon or client that talks to WordPress over a
generic bridge protocol. This is useful when the chat surface is not implemented
as a WordPress plugin process.

```text
external daemon / mobile client / message relay
-> Agents API bridge endpoint
-> chat ability
-> queue assistant response
-> webhook or poll delivery
-> client ack
```

Agents API owns the generic bridge registration, queue-first delivery, pending
polling, and ack logic so runtimes do not copy product-specific bridge code.

### Upload a conversation file

Call `agents/upload-file` with `POST /wp-abilities/v1/abilities/agents/upload-file/run`
using the standard Abilities API body:

```json
{"input":{"filename":"notes.txt","data":"SGVsbG8="}}
```

The ability saves to the WordPress Media Library as the signed-in user, who must
have `upload_files`. It accepts agent-scoped application passwords without
opening `/wp/v2/media`. WordPress enforces the site's allowed file types and
upload size limit, and determines the media type. Markdown is accepted here even
though WordPress doesn't list it. Permission, file type, size, and invalid base64
errors are reported separately.

The response contains `attachment_id`, `url`, `filename`, `media_type`, and `size`
(in bytes) of the file WordPress serves; large images can be scaled down. Clients can send the returned URL as a conversation file part.
**Anyone with the URL can access the file**, even if the conversation is private.

### A2A JSON-RPC endpoint

Agents API implements the [A2A 1.0](https://github.com/a2aproject/A2A/blob/v1.0.1/docs/specification.md)
JSON-RPC binding for chat. Fetch a public Agent Card at
`GET /.well-known/agent-card.json` or at
`GET /wp-json/agents-api/v1/agent/{slug}/agent-card.json`. Send RPC requests to
the first `supportedInterfaces` entry's `url` with the `A2A-Version: 1.0` header;
the URL includes the `rest_route` query string on plain-permalink sites.

| `A2A-Version` header | Behavior |
| --- | --- |
| `1.0` | A2A 1.0 methods and JSON shapes, described below. |
| `0.3`, absent or empty | Legacy A2A 0.3 (`message/send`, `message/stream`, `tasks/get`, `ListTasks`), kept only for released Studio builds and **scheduled for removal**. New clients must send `1.0`. |
| anything else | `VersionNotSupportedError` (`-32009`), with `error.data` `[{"@type":"type.googleapis.com/google.rpc.ErrorInfo","reason":"VERSION_NOT_SUPPORTED","domain":"a2a-protocol.org","metadata":{"requestedVersion":"…","supportedVersions":"1.0"}}]`. |

`tasks/send` and `tasks/sendSubscribe` are not supported in either version.
On servers that reserve `.well-known` for static files, forward this specific path
to WordPress. For a subdirectory site the path is relative to its home URL.

Register an agent with `human_facing => true` during `wp_agents_api_init`, or
filter `wp_agent_is_human_facing` (boolean, `WP_Agent`). The flag defaults to false
and also appears in each `agents/list-accessible-agents` entry. It controls
public discovery, not permission to invoke the endpoint. Chat still uses the
canonical `agents/chat` authorization gate. Authenticate with WordPress Basic
application passwords over HTTPS, or with a same-origin login cookie and a
`wp_rest` nonce in `X-WP-Nonce`.

For external clients such as Studio, `wp_create_agent_application_password()`
creates a credential scoped to `/agents-api/v1/agent/` and
`/wp-abilities/v1/abilities/agents/`. For example, a client can call
`/wp-abilities/v1/abilities/agents/list-channels/run` to list channels the user
can read. A user can read a channel they've posted in, a channel where they're a
`user:` member (set with `agents/update-member`, directly or on a parent
channel), and a native channel whose `visibility` is `site`, which everyone on
the site's team can read and post in. The team is the people with the
`agents_team_member` capability: by default those who can edit posts, plus anyone
who accepted an invite from someone who can add people to the site. A customer or
subscriber with only an account doesn't have it. Check it with
`current_user_can( 'agents_team_member' )`, and use `add_cap()` or `remove_cap()`
to change it for a person or role. Native channels default to `members`. Bridged channels keep their platform's access and can't be
opened to the site. Each ability's permission callback still decides access.
`agents/list-channels` and `agents/get-channel` return `main_activity_gmt`, the
GMT time of the last message in the main conversation, or `null` if it has none.
Thread replies and channel renames don't change it.

They also return `viewer_access`, what the signed-in person can do with the
channel: `can_update` (members and settings), `can_delete` and `can_leave`, with
their own `member` identity. It is `null` for agent tokens. Use it to decide which
actions to show without another request; each ability still checks access.
`agents/list-conversation-sessions` returns `viewer_access` with `member` and
`can_leave` for each conversation in a channel.

Channel membership and agent access are separate. Membership decides who can
read a channel; WordPress decides who can chat with each agent (an access grant,
`manage_options`, or the `agents_chat_permission` filter). Adding someone to a
channel doesn't give them access to its agent. The check runs for every agent
that would answer a message, including mentioned ones, against the person who
sent it. When `agents/create-channel` names an agent, it also requires chat access to it.
In a channel or session, `agents/list-members` includes `can_chat` on each agent
row, using the same access check as message routing. Use it to show which agents
the caller can address, not to predict whether a response policy will make them
answer. Unregistered agents show `false`; people and the site roster have no such
field. For an individual agent outside a roster, use `agents/can-access-agent`.

A host that runs an agent's tools with its own access to the site, not the user's, must
also apply `chat_tools` from the same answer.

To create a native channel, call `agents/create-channel` with a `name`, and
optionally the `agent` that answers in it, a native `parent_id` you can read, a
`visibility`, and other `members` (`user:<id>`). The creator and the agent become
members, and the agent answers every message. Without an `agent`, people talk to
each other, and an agent answers only once someone who can chat with it mentions it. The creator can manage the
channel's members with `agents/update-member`. By default people with
`edit_posts` can create channels; filter `agents_api_can_create_channel` to
change that. Set `site_url` when the channel is about one
site, on this WordPress or elsewhere: agents answering there are told which site
is meant, and nobody gains access to it. `agents/update-channel` changes the
`name`, `visibility`, `site_url` or `instructions` later, for people who can
manage the channel (`null` clears the site). Agent tokens cannot update channels.

Set `instructions` when creating or updating a channel to guide every agent on
every turn in its main conversation and threads. The field accepts up to 2,048
characters, preserves line breaks, and rejects longer text with HTTP 400. Omit
it on update to keep the current text; send `null` or `""` to clear it. Channel
objects return the stored text or `null`, and anyone who can read the channel
can read its instructions. Instructions are local to this WordPress site, so
managers can also set them on direct and bridged channels without changing those
channels' other restrictions. A child channel's prompt includes its immediate
parent's instructions first, then its own. Edits apply on the next turn, even
in existing threads.

Don't put secrets in instructions. People in a child channel can see its parent's
instructions through the composed chat context or an agent's replies, even if
they can't read the parent channel.

To permanently delete a native channel and its conversations, call
`agents/delete-channel` with its local `id`; success returns `{ "deleted": true }`.
For ordinary native channels, only the creator or a site manager can delete it,
and sub-channels must be deleted first. Agent tokens cannot delete channels,
and bridged channels must be managed on their platform.

To start a private conversation, call `agents/open-direct-channel` with
`member: "user:<id>"` for another person on the site team or
`member: "agent:<slug>"` for an agent you can chat with. Only signed-in team
members can open one. Both people get the same channel regardless of who opens
it first. The channel is private to the pair, even from site administrators.
Neither person can delete a people-only direct channel; a person can delete
one they share with an agent. The name, visibility, and members are fixed.

Open its main conversation with `agents/create-conversation-session` and
`main: true`. The paired agent answers there, not in a new thread, and mentions
cannot bring in other agents. `agents/open-direct-channel`, `agents/get-channel`,
and `agents/list-channels` return `direct_member` as `{ member, name, avatar_url }`
for the other member. A deleted person or unregistered agent still has a member
key but no name. For other channels, including channels created with
`kind: "direct"` in another way, `direct_member` is `null`.

Start a thread in a channel with `agents/create-conversation-session`
and `session_owner` `{ "type": "channel", "key": "<channel id>" }`, then chat in
it with its `session_id`. In a channel thread, `agents/chat` doesn't need an
`agent`: the message is saved, and the members and `mentions` decide who answers.
With nobody to answer, `responders` is empty. List a channel's
threads with `agents/list-conversation-sessions` and the same `session_owner`.
When a thread starts from a message and no title is supplied, its title is a
one-line prefix of the message text. Longer titles are shortened at a word
boundary where possible and end in `…`, fitting within 80 characters. A message
without text leaves the title empty.

Read messages with `agents/get-conversation-session`. In native channels,
including the main conversation, messages people post have their WordPress user
ID as a string in `metadata.author_id`, whether or not they are the reader.
`session.viewer` identifies the authenticated caller: `agent:<slug>` for an agent
token, `user:<id>` for a caller acting as a WordPress user, or `null` when neither
identity is available. An app can compare `session.viewer` with `user:` followed
by a native message's `metadata.author_id` to mark the reader's own messages.

### Tool steps in transcripts

Everyone with conversation read access sees the same ordered `tool_call` and
`tool_result` steps. Only the WordPress user who started that turn and readers
with `manage_options` can see its tool input and output, including error text.
For an owner-backed automation, the owner counts as the requester. When Agents
API cannot establish the requester from server records, ordinary readers do not
receive the details. Client-supplied authors, principals and display settings do
not grant this access.

A withheld step keeps its ID, type, and public tool fields such as
`payload.tool_name`, `payload.tool_call_id`, `payload.label`, `payload.turn`, and
`payload.success`, where available. It omits `content` and private payload and
metadata fields, and sets `metadata.details_withheld: true`. Runtimes can set
`payload.label` to a short display label. **Labels are public to everyone who can
read the conversation; never put private data, arguments, results or error text
in them.** A2A history uses a data part for each projected tool step.

Channel and thread reads use the same policy. Search only matches tool output
visible to the reader. To export a conversation for a reader, page through
`agents/get-conversation-session`; do not export directly from the persistence
store. WordPress content exports do not include the conversation post type, and
backend migrations are trusted storage operations, not reader-facing exports.

Agents receive at most the tool details available to the requester of their
turn, not the privileges of their host. A runtime with conversation read access
can pass its `run_id` and `claim_token` when reading the conversation or composing
chat context to keep the details of its own run for continuation. A claim does
not grant conversation access or expose other requesters' tool details.
Bridged author IDs belong to the external platform, not necessarily WordPress.

`session.active_agents` lists the slugs of the agents working on a turn in the
conversation now, and `session.next_agents` those whose turn comes after, in
order. Everyone who can read the conversation gets both, so an app can show who
is working whoever asked. An agent that waits for an approval, a tool result or
its own computer isn't active.

#### Waits and activity

Conversation reads return `session.waiting_agents` and `session.activity`.
A2A `GetTask` and `ListTasks` put the same arrays in `metadata.waitingAgents`
and `metadata.activity`. A wait is `{ agent, wait_id, wake_at, reason }`; an
activity line is `{ agent, run_id, label }`. Only people and agents with read
access to the conversation can see them. Render `reason` and `label` as plain
text: Agents API strips tags, collapses line breaks and whitespace, and keeps
at most 160 characters. Neither field is a transcript message.

- **Set a wait:** Call `agents/set-chat-wait` with `run_id`, `claim_token`,
  `wake_at` (an ISO 8601 UTC timestamp, such as `Date.toISOString()`), and an
  optional `reason`. Save the returned `wait_token` privately. There is one
  wait per agent in a conversation; a later running turn of the same
  agent replaces or clears it with its own claim, which also ends the old token.
  Change it with `session_id`, `agent`, `wait_token`, and the new `wake_at` and
  `reason` (omitting `reason` clears it). Pass `wake_at: null` to clear the wait.
  This credential cannot write the run or transcript. Use the same `workspace`
  on all calls if the run used an explicit one.
- **Check now and Cancel:** The client calls `agents/request-chat-wait` with
  `session_id`, `agent`, `wait_id`, `action` (`wake_now` or `cancel`), and a
  unique `request_id` (for example, a UUID). Reuse the ID on retry: the same
  request queues one event and emits one `agents_chat_run_input_queued`
  notification after commit. The caller must be able to read and send to the
  agent in the conversation. The notification carries the original `run_id`,
  `session_id`, `agent_slug`, `queued_message_id`, `wait_id`, `request_id` and
  `action`; it carries no credential. The original runtime uses `session_id`,
  `agent`, and `wait_token` with `agents/claim-chat-run-input` to atomically
  drain `{ events, count }`, even after that run is gone. The notification is
  a wake-up hint; runtimes can also poll the queue. There is no automatic
  redelivery of a claimed event.
- **Wait lifetime:** Setting a wait does not suspend a run or block the next
  turn. New messages and wait controls do not clear it; the runtime decides
  when to clear it. Agents API does not schedule the wake. A wait and its
  controls expire five minutes after `wake_at` if the runtime hasn't cleared
  or rescheduled it. A wait accepts up to 100 distinct control requests.
- **Activity:** Send a short public label to
  `agents/set-chat-run-activity` with `run_id` and `claim_token`. Pass `null`
  to clear it. Each update replaces the previous line; unchanged labels do
  not write state. The line disappears when the run stops running.

Poll `agents/list-mentions` as a signed-in WordPress user to get mentions of
that user, newest first. Pass `limit` (default 20, maximum 100) and optionally
`after_gmt` (`Y-m-d H:i:s`, UTC) to return only mentions strictly newer than that
second. The ability returns `mentions` with `session_id`, `session_title`,
`channel` (the same as ListTasks' `metadata.channel`, or `null`), `message_id`,
`author` (the message's author metadata), `preview` (up to 140 plain-text
characters), and `created_gmt`. Each result requires current read access to its
conversation. The built-in table store records new mentions only, without
backfilling older messages or tracking whether a mention has been seen. Other
conversation stores return an empty list.

For a signed-in person, use `added_only: true` without an owner to find threads
shared directly with them outside channels they can already read. To leave a
readable native channel or conversation where you are a direct member, call
`agents/update-member` with the channel or session scope, `operation: "remove"`,
and `member: "user:<your ID>"`. This doesn't work for agent tokens or fixed direct
channels. Leaving a members-only channel also removes your direct memberships
in its conversations and any participant access from past posts. Leaving a
thread removes it from your added-thread list.
`agents/list-tasks` lists one agent's conversations, so it leaves these out. A2A addresses one agent per URL, so
send these messages with `agents/chat`. The
credential cannot authenticate other REST routes (including the abilities listing
and other ability namespaces) or XML-RPC.

To bring in a teammate, call `agents/create-invite` with the `channel_id` and the
`agents` they may chat with, or `*` for every agent people can chat with on the
site, including agents added later (site administrators only). It returns a `url` once, which opens a page on the
site where the person accepts. A client with a signed-in person can pass the
`token` to `agents/accept-invite` instead. Accepting joins the channel and grants
operator access to those agents. It also puts the person on the site's team
(`agents_team_member`) when the inviter can add people to the site, and gives
nothing else. With an `email`, set
`send_email` to have the site email the link. If that address has no account, the
page creates one, provided the inviter has `create_users`. Without an `email`, the
invite is a link: anyone who has it can join, until it expires or is cancelled. A
visitor without an account enters their email address, and the site sends that
address its own single-use invite, which creates the account. Someone who was
removed can't rejoin with a link they already used. The site sends at most 50 of
these emails a day per link and 3 per address; filter
`agents_api_invite_confirmation_limits` to change that. Filter `agents_api_invite_email` to
change the email and `agents_api_invite_redirect` to choose where people land. Inviting
takes managing the channel and being able to give access to every named agent,
checked on creation and again on acceptance; filter `agents_api_can_invite` to
change who can. For a person who is
new to the site, the invite also carries a WordPress `role`, `subscriber` by
default, which takes `promote_users` to set and can't be one that manages the
site or its users. A link gives only `subscriber`. Invites with an `email` work
once, and every invite expires after `expires_in_days` (7 by
default, 30 at most). See what is pending with `agents/list-invites`, and cancel
with `agents/cancel-invite`.

A host with its own accounts can send its own invites instead of this site's email:

- Filter `agents_api_deliver_invite` to send one when `send_email` is set. Return `true`
  once it is sent, a `WP_Error` to withdraw the invite, or `null` to send this site's email.
  `url` is then empty, because the person accepts on the host.
- Call `AgentsAPI\Core\Database\Chat\agents_accept_invites_by_email( $user )` when a person
  joins the site. It accepts the open invites sent to their address, so call it only for an
  address the person controls.
- Use the `agents_api_invite_cancelled` action to withdraw the host's invite.
- Return `false` from `agents_api_invite_creates_accounts` to stop the invite page from
  creating accounts on the site.

Register an agent with `icon_url` (an HTTP or HTTPS image URL) to give it an
avatar. The card publishes it as `iconUrl`, and clients can show it next to the
agent's name.

Example card:

```json
{
  "name": "Help",
  "description": "Answers site questions.",
  "supportedInterfaces": [
    {"url": "https://example.test/wp-json/agents-api/v1/agent/help", "protocolBinding": "JSONRPC", "protocolVersion": "1.0"},
    {"url": "https://example.test/wp-json/agents-api/v1/agent/help", "protocolBinding": "JSONRPC", "protocolVersion": "0.3"}
  ],
  "version": "0.22.0",
  "capabilities": {"streaming": true},
  "defaultInputModes": ["text/plain"],
  "defaultOutputModes": ["text/plain"],
  "skills": [{"id": "help", "name": "Help", "description": "Answers site questions.", "tags": ["chat"]}],
  "securitySchemes": {
    "applicationPassword": {"httpAuthSecurityScheme": {"scheme": "Basic"}},
    "wordpressNonce": {"apiKeySecurityScheme": {"location": "header", "name": "X-WP-Nonce"}}
  },
  "securityRequirements": [
    {"schemes": {"applicationPassword": {"list": []}}},
    {"schemes": {"wordpressNonce": {"list": []}}}
  ]
}
```

The card also keeps the legacy 0.3 fields (`protocolVersion: "0.3.0"`, `url`,
`preferredTransport`, `security`, and the flat `type`/`scheme`/`in` keys in each
security scheme) for released Studio builds. They will be removed with the 0.3
path; 1.0 clients should ignore them.

If a runtime supports image attachments, advertise its MIME types with
`agents_a2a_image_input_modes` and/or `agents_a2a_image_output_modes` (list of
image MIME types, `WP_Agent`). Input file parts are forwarded as canonical
attachments. Text is always advertised.

Both send methods accept file-only turns. In A2A 1.0, use a part with `url`
(or base64 `raw`) and optional `filename` and `mediaType`. In A2A 0.3, use
`kind: "file"` with a `file` object containing `uri` (or base64 `bytes`) and
optional `name` and `mimeType`. Use absolute HTTP(S) URLs. URL files are saved
on the sender's message and returned as file parts in task and conversation
history. Inline data is available to the receiving runtime for the live turn
only; it is not saved or returned in history.

The default chat handler sends images and PDFs as file parts when the selected
model supports the inputs. It includes UTF-8 plain text, Markdown, CSV, and JSON
as named text parts. It reads URL attachments only from the local Media Library,
using the acting person's read permissions on each turn; it never fetches URLs
over HTTP. Each model turn considers the four newest files across the prompt
and history, with a 5 MiB limit per image or PDF and a 32 KiB
limit per text file. When a file cannot be included, the model sees a notice with
its name, media type, and URL when available.

#### A2A agent directory

The well-known card defaults to the first human-facing agent in registration
order. `agents_a2a_primary_agent` receives that slug and the slug-keyed set of
human-facing agents; return one of those slugs to change the primary. When other
agents are discoverable, the primary card includes an optional
`capabilities.extensions` entry with URI
`https://github.com/Automattic/agents-api/blob/main/docs/external-clients.md#a2a-agent-directory`.
Its `params.agentCardUrls` is a list of absolute URLs for the other agents' cards.

#### A2A client context v1

Every card declares the optional A2A extension
`https://github.com/Automattic/agents-api/blob/main/docs/external-clients.md#a2a-client-context-v1`.
It uses only standard A2A extension mechanics: a client activates it with the
`A2A-Extensions` header and `message.extensions`, and puts an object under the
URI in `message.metadata`:

```json
{
  "message": {
    "role": "user",
    "parts": [{ "text": "What changed on the site today?" }],
    "extensions": ["https://github.com/Automattic/agents-api/blob/main/docs/external-clients.md#a2a-client-context-v1"],
    "metadata": {
      "https://github.com/Automattic/agents-api/blob/main/docs/external-clients.md#a2a-client-context-v1": {
        "client": { "name": "acme-desk", "label": "Acme Desk", "version": "1.7.0" }
      }
    }
  }
}
```

- `client.name`: lowercase slug of the app the user is talking from. The
  `turn-surface` context section renders it, for example `You are replying in Acme Desk.` for `acme-desk`
- `client.label`: optional display name, for example `Acme Desk`. When present
  it replaces the slug in the `turn-surface` line (`You are replying in Acme Desk.`).
  In a channel with a stored connector, the connector always wins over these
  hints. In a native channel (no connector), the app label is used first, then
  the app name. If neither is supplied, the line shows only the channel and
  thread details; `source` is not used as an app name.
- `client.version`: optional app version.
- Other keys are app-owned and reach the turn's `client_context` unchanged.

The server sets `source` to `jsonrpc`. Channel, parent and thread details come
from the stored session and channel, never from this object.

#### Composing chat context for another runtime

A runtime that runs turns itself, outside `agents/chat`, can ask the site for
the same context text with the read-only `agents/compose-chat-context` ability
(REST: `GET /wp-abilities/v1/abilities/agents/compose-chat-context/run`) or
WP-CLI:

```sh
wp agents chat-context --user=alice --agent=support --session-id=<id> \
  --client-context='{"client_name":"acme-desk","client_label":"Acme Desk"}'
# {"text":"You are replying in Acme Desk.","tools":null}
```

Input: optional `agent`, `session_id`, and `client_context` (the turn's
`client_context` keys, such as `client_name`, `client_label`, `source`). The
session must be readable by the caller. The same turn-surface rules above apply
here and in `agents/chat`. When a channel message is routed to multiple agents,
each turn uses the same client hints. Output:

- `text`: exactly what `agents/chat` passes to its runtime as
  `context_sections`, and an empty string when nothing is known.
- `tools`: the only tools `agent` may run in the turn when it answers the
  caller, the same list as `chat_tools` from `agents/can-access-agent`. The
  runtime enforces it. When it runs the turn for someone other than the caller,
  it also applies that person's `chat_tools`.

`wp agents chat-context` also shows the turn agent's resolved response settings
and how to change them when the selected `--user` can manage membership for the
session. It includes a channel-wide command when the caller can manage the native
channel. This guidance is CLI-only and is omitted where local settings do not
apply (for example, in direct channels).

To list or set members at a session or channel scope:

```sh
wp agents members list --user=alice --session='<id>'
wp agents members update --user=alice --session='<id>' --member=agent:bot-a \
  --policy='{"respond":"never"}'
```

Use exactly one of `--session=<id>` and `--channel=<id>`, and use `--remove`
instead of `--policy` to remove an explicit membership. Member keys are
`agent:<slug>` or `user:<id>`. Setting a policy replaces local overrides, so
include any you want to keep. Both commands return JSON and use the registered
abilities' permissions for the selected user.

#### Sending a message and recovering a task

POST a JSON-RPC request to the interface URL with `A2A-Version: 1.0`:

```json
{"jsonrpc":"2.0","id":1,"method":"SendMessage","params":{"message":{"role":"ROLE_USER","messageId":"msg-1","contextId":"client-context-1","parts":[{"text":"Hello"}]}}}
```

Parts use the 1.0 shape without a `kind` discriminator: `{"text": …}`,
`{"data": …}`, or a file as `{"url": …}` or `{"raw": "<base64>"}` with optional
`filename` and `mediaType`. Roles are `ROLE_USER` and `ROLE_AGENT`.

`SendMessage` returns `{"task": Task}`: `id` is the server-generated run id,
`contextId` is the session id, `status.state` is a `TASK_STATE_*` value
(`TASK_STATE_COMPLETED`, `TASK_STATE_WORKING` while a queued run is pending,
`TASK_STATE_SUBMITTED` while its agent is offline, which `status.message` says,
`TASK_STATE_FAILED`, `TASK_STATE_CANCELED`, …), and `status.message` can contain
an agent reply with both `taskId` and `contextId`. A new turn gets a new task;
an answer to an interactive question stays on the task that asked it.
Use `message.contextId` to continue a conversation or to create a new one with
that id. Omit it to start a new conversation: the server generates a `contextId`
and returns it in the Task. A `message.taskId` must name a readable task in the
same context; a terminal task cannot be continued (`UnsupportedOperationError`,
`-32004`). Context ids accept up to 128 ASCII letters, digits, `_`, `.`, `:`,
and `-` (`pending:` is reserved). Contexts are checked against the calling
principal, workspace, and target agent.
Contexts need a durable store. A site with agents uses the bundled table store
unless it supplies its own or turns that off. The bundled table and posts stores implement `WP_Agent_Named_Conversation_Store`;
custom stores implement that interface to support client-chosen ids.

Call `GetTask` with `params: {"id":"<task-id>"}` on the same endpoint to
recover current state, the sender's messages with URL files, and this run's
agent replies in `history`. An unknown or
unreadable task returns `TaskNotFoundError` (`-32001`). A queued runtime should
return a canonical pending outcome, then append or update reply messages and
set run status using the claim-bound chat-run write abilities. Task recovery is
scoped to the same principal and agent and follows the run store's retention
policy. Pass `historyLength` to limit the returned history; `0` omits it. Model
discovery and selection are not part of this A2A contract yet.

`CancelTask` with `params: {"id":"<task-id>"}` asks the runtime to cancel a
running task through the canonical `agents/cancel-chat-run` path and returns the
Task. A task in a terminal state returns `TaskNotCancelableError` (`-32002`).

#### Showing and answering interactive questions

An open question appears as `TASK_STATE_INPUT_REQUIRED` in `GetTask`,
`ListTasks`, and stream status updates. Its message carries the same canonical
`metadata.input_required` object in A2A history and in the message returned by
`agents/get-conversation-session`:

```json
{
  "text": "Which site should I use?",
  "choices": [{ "label": "Staging", "description": "Test changes here" }],
  "multiple": false,
  "allow_text": true,
  "max_files": 0,
  "state": "open"
}
```

`description` is optional; `max_files: 0` means no files. `allow_text` means
clients may offer a custom answer in addition to the choices. `state` is
`open`, `answered`, or `cancelled` (including expired or ended runs). Only the
latest question on a run can be open.

A runtime asks by appending a message of type `input_required` to its run, with
the question as `content` and what it accepts in `payload.input_required`:
`choices`, `multiple`, `allow_text` and `max_files`, all optional, but at least
one way to answer. Ask several questions one after another. Without a valid
`payload.input_required` the message is shown as plain text. Approval requests are separate.

Send the chosen labels or custom answer in the usual text parts, or files in
file parts, using `SendMessage` with `message.taskId` set to the asking task.
Clients can send `message.metadata.answer_to` with the question's `messageId`
to guard against answering a newer question on the same task. An accepted
answer returns HTTP 202 and the same task. It is queued once for the waiting
runtime and saved once as a user message with `metadata.answer_to` and the
answering user's attribution. Closed questions return `UnsupportedOperationError`
(`-32004`) without starting another turn. To send a regular message instead,
use `contextId` without `taskId`.

Ability clients can use `agents/queue-chat-message` with `session_id`,
`run_id`, and optionally `question_id` (the transcript message ID). The same
queue permissions and size limits apply, including in channels and their
threads. Runtimes receive accepted answers with `agents/claim-chat-run-input`,
including `question_id` for matched answers. They do not need to append another
transcript message for the answer. File URLs are saved to history; inline file
data is only delivered to the runtime.

#### Listing tasks with `ListTasks`

`ListTasks` lists readable tasks on this agent, including shared conversations,
most recently updated first. Every `id` can be read with `GetTask`. Filter with `contextId`, `status`
and `statusTimestampAfter`; paginate with `pageSize` (1–100, default 50) and
`pageToken`. `historyLength` (default 0, capped at 100) and `includeArtifacts`
(default `false`) add messages and replies. Finished tasks are kept for one day,
up to the site's 100 most recent, so use `agents/list-tasks` below to list
conversations.

#### Listing conversations with `agents/list-tasks`

The `agents/list-tasks` ability lists readable conversations for an agent,
newest activity first, in the legacy 0.3 task shape. Each task's `id` and
`contextId` are both the session ID, and its state is `completed`. It takes the
same params as `ListTasks`. Legacy 0.3 `ListTasks` requests return the same list.

To sync, pass `statusTimestampAfter` (ISO 8601, for example
`2026-01-02T12:00:00Z`). Only tasks whose `status.timestamp` is at or after it
are returned, and `totalSize` counts only those. The timestamp is the
conversation's latest activity, to the second, so pass the newest
`status.timestamp` you've already seen and update the tasks you get back by
`id`. A conversation in a channel you just joined can be older than your
timestamp; refetch without the filter when `agents/list-channels` shows a new
channel.

Run the ability with GET at
`/wp-abilities/v1/abilities/agents/list-tasks/run`. Pass the agent slug as
`agent` in the ability input along with any ListTasks params (for example,
`?input[agent]=support-agent&input[pageSize]=20`, with the brackets URL-encoded).
The response contains `tasks`, `nextPageToken`, `pageSize` and `totalSize`.

With `protocolVersion` set to `1.0`, the ability returns what a 1.0 `ListTasks`
request does: the caller's own turns, with the `status` and `includeArtifacts`
params. `agents/get-task` and `agents/cancel-task` take `agent` and `id` and
return the 1.0 `Task`, for a host that serves A2A on the site's behalf.

For a channel-owned session, `metadata.channel` identifies the channel and its
immediate parent (for example, a Discord server):

```json
{
  "id": "42",
  "connector": "discord",
  "externalId": "9002",
  "name": "general",
  "kind": "channel",
  "parent": { "id": "7", "connector": "discord", "externalId": "9001", "name": "Community" }
}
```

IDs are strings, empty names are `null`, and `parent` is `null` if no parent
channel can be resolved. User-owned sessions omit `metadata.channel`. This
field does not include stored channel metadata or participant information.

#### Streaming

`SendStreamingMessage` uses the same params and sends JSON-RPC results as SSE
`data:` frames. Each `result` is a 1.0 `StreamResponse`: a `task` comes first,
followed by `artifactUpdate` text chunks and/or `statusUpdate` events. The
stream closes after a terminal state (for example `TASK_STATE_COMPLETED`); 1.0
has no `final` flag. A completed reply is always an artifact with the ID
`<task-id>-reply`, in streams and in `SendMessage` and `GetTask` results.

```text
data: {"jsonrpc":"2.0","id":1,"result":{"task":{"id":"run-1","contextId":"ctx-1","status":{"state":"TASK_STATE_WORKING","timestamp":"2026-01-01T00:00:00Z"}}}}

data: {"jsonrpc":"2.0","id":1,"result":{"artifactUpdate":{"taskId":"run-1","contextId":"ctx-1","artifact":{"artifactId":"run-1-reply","parts":[{"text":"Hello"}]},"append":false,"lastChunk":true}}}

data: {"jsonrpc":"2.0","id":1,"result":{"statusUpdate":{"taskId":"run-1","contextId":"ctx-1","status":{"state":"TASK_STATE_COMPLETED","timestamp":"2026-01-01T00:00:01Z"}}}}
```

`SubscribeToTask` with `params: {"id":"<task-id>"}` reconnects to a running
task: it streams the current `task`, then follows status updates if a waiting
slot is available. A task already in a terminal state returns
`UnsupportedOperationError` (`-32004`); call `GetTask` instead.

Legacy 0.3 requests (`A2A-Version: 0.3` or none) keep `message/stream` with
`kind`-discriminated results (`task`, `artifact-update`, `status-update` with
`final: true`) until the 0.3 path is removed.

A streaming runtime registered with `register_chat_stream_handler()` emits
canonical `array( 'type' => 'content', 'text' => $chunk )` deltas and returns the
same canonical result as its synchronous handler. Without a stream handler,
the synchronous runtime is used. Queued runs stream newly persisted replies
until completion, disconnect, or the bounded wait (600 seconds by default;
`agents_a2a_stream_timeout_seconds` can lower it). The
`agents_a2a_max_waiting_streams` filter receives the limit (default `2`) and the
canonical input. It limits waiting streams per site on each machine; set it
below the site's PHP worker count, or use `0` to disable waiting. Streams
generating a reply in the request do not need a waiting slot.

If all slots are busy or the server cannot use its local lock files,
`SendStreamingMessage` and `SubscribeToTask` close after sending the task
snapshot, without another event. Neither this early close nor a wait timeout
changes the task state. Poll `GetTask` with the returned task ID if the stream
closes before the task finishes.

## Connectors API Boundary

WordPress Connectors API is the default registry and settings layer for
external services when available.

Connectors own service metadata:

- connector ID
- display name and description
- logo
- connector type
- credential setting names
- environment/constant/database key source metadata
- plugin install/activate metadata
- connected status metadata where the auth method fits

Agents API owns agent semantics:

- chat ability contract
- connector and bridge message context
- external conversation to session mapping
- webhook verification and inbound idempotency helpers
- queue-first remote bridge delivery
- pending and ack semantics
- bridge authorization state that Connectors cannot represent yet

Potential connector types:

```text
agent_connector
agent_bridge
messaging_provider
```

Potential connector IDs:

```text
telegram
slack
discord
whatsapp-cloud
local-relay
matrix
beeper
```

Connectors currently supports `api_key` and `none` authentication methods. That
is enough for many webhook secrets, bot tokens, and access tokens. It is not yet
enough to model OAuth2, PKCE, scoped per-agent bridge credentials, callback URL
registration, or per-client send/pending/ack scopes. Those richer bridge auth
states should remain in Agents API services unless or until Connectors grows a
native representation. The detailed boundary is defined in [Bridge Authorization And Onboarding](bridge-authorization.md).

## Shared Primitives

The following primitives are part of Agents API because they are shared by
direct connectors and remote bridges.

### Chat Ability Contract

Agents API already registers `agents/chat` as the canonical runtime-agnostic
chat dispatcher. `WP_Agent_Connector` builds and dispatches this input shape:

```php
array(
	'agent'      => 'agent-slug',
	'message'    => 'user message text',
	'session_id' => 'optional-existing-session-id',
)
```

and expects either a single reply:

```php
array(
	'session_id' => 'session-id',
	'reply'      => 'assistant text',
	'completed'  => true,
)
```

or assistant messages:

```php
array(
	'messages' => array(
		array( 'role' => 'assistant', 'content' => 'assistant text' ),
	),
)
```

To switch agents, keep the returned `session_id` and change `agent` on the next turn. The caller still needs permission to chat with the new agent. A session keeps its starting agent; stored replies and tool messages identify the answering agent in `metadata.agent_slug`. The native handler gives the answering agent the whole thread and presents other agents' replies as attributed context rather than as its own words. If a turn is still running, wait for it to finish before starting another turn in the same session.

The bridge-ready input preserves those fields and adds optional metadata:

```php
array(
	'agent'          => 'agent-slug',
	'message'        => 'user message text',
	'session_id'     => 'optional-existing-session-id',
	'attachments'    => array(),
	'client_context' => array(
		'source'                       => 'connector',
		'connector_id'                 => 'slack',
		'client_name'                  => 'slack',
		'external_provider'            => 'slack',
		'external_conversation_id'     => 'opaque-channel-or-thread-id',
		'external_message_id'          => 'opaque-message-id',
		'room_kind'                    => 'dm',
		'host_context'                 => array(
			'opaque_id' => 'optional-caller-owned-id',
		),
	),
)
```

Runtime adapters can decide which metadata affects prompt policy, routing,
storage, or observability.

Clients may include additional opaque `client_context` metadata when a turn
should be associated with selected material, whether that material is docs,
memory, tool output, search results, files, CRM records, support articles, or
another host-defined source. The example `host_context` key above is
caller-owned, not an Agents API schema requirement. Agents API preserves the
envelope and forwards it to host-owned permission/access hooks; it does not
define the source model, lookup algorithm, authorization policy, or prompt
assembly rules. Hosts that support scoped context selection should validate any
opaque values against their own workspace/access model before using them.

### Normalized External Message

Transport plugins should parse platform payloads into a common message shape
before calling the agent loop:

```php
array(
	'text'                     => 'user message text',
	'connector_id'             => 'telegram',
	'external_provider'        => 'telegram',
	'external_conversation_id' => 'opaque-chat-id',
	'external_message_id'      => 'opaque-message-id',
	'sender_id'                => 'opaque-sender-id',
	'from_self'                => false,
	'room_kind'                => 'dm',
	'attachments'              => array(),
	'raw'                      => array(),
)
```

Agents API defines this normalized shape with `WP_Agent_External_Message`.
Connector plugins still own vendor-specific parsing.

### Session Mapping

Direct connectors and remote bridges both need this mapping:

```text
connector_id + external_conversation_id + agent
-> session_id
```

`WP_Agent_Connector_Session_Map` provides this mapping with an option-backed
default and a replaceable store contract for connector subclasses and remote
bridge services.

### Webhook Safety

Most webhook connectors need the same small safety helpers:

- HMAC SHA-256 verification with `hash_equals()`
- empty-secret rejection
- `sha256=<hex>` header support
- TTL-backed inbound duplicate suppression keyed by external message ID
- explicit silent-skip results for self messages and non-chat events

Agents API provides these helpers with `WP_Agent_Webhook_Signature` and
`WP_Agent_Message_Idempotency` so every connector does not copy slightly different
security-sensitive code.

### Remote Bridge Delivery

Remote bridge clients need durable delivery semantics:

```text
assistant response generated
-> enqueue queue item
-> attempt webhook delivery
-> keep pending until client acknowledges
-> allow polling as recovery path
```

Agents API provides generic PHP services for:

```text
register bridge callback
queue outbound bridge messages
list pending outbound messages
ack delivered messages
```

The bridge protocol calls the canonical chat ability contract rather than
any runtime-specific ability shape.

## What Stays Out Of Agents API

Agents API does not own product or platform details:

- Slack-specific event envelope parsing
- Discord-specific interaction handling
- Telegram-specific bot setup
- WhatsApp Graph API settings pages
- local bridge process management or pairing UI
- runtime-specific token table names
- runtime-specific mode prompts or bridge guidance copy
- product-specific onboarding copy
- product-specific approval UX

Those belong in connector plugins, bridge clients, or runtime adapters.

Related tracking issues:

- https://github.com/Automattic/agents-api/issues/100
- https://github.com/Automattic/agents-api/issues/101
- https://github.com/Automattic/agents-api/issues/102
- https://github.com/Automattic/agents-api/issues/103
- https://github.com/Automattic/agents-api/issues/104
