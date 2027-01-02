# Default Stores Companion Proposal

Issues: https://github.com/Automattic/agents-api/issues/78, https://github.com/Automattic/agents-api/issues/235

`agents-api` remains the canonical substrate for contracts, value objects, and provider-neutral runtime seams. Concrete persistence policy belongs outside this repository unless the policy itself becomes a generic contract.

## Current default

A site with at least one registered agent saves its conversations in the
[table backend](#table-backend-614), so an agent can be talked to as soon as it
exists. A site without agents gets no tables. A host store on
`wp_agent_conversation_store` always wins, at any priority. To save nothing:

```php
add_filter( 'agents_api_enable_default_conversation_store', '__return_false' );
```

A caller that keeps the conversation itself can still send it as `history` in
`agents/chat`. It is used when there is no saved session to continue.

The decision below is the original one for #235, when the store was opt-in.

The approval store is separate from this proposal and also on by default. See
[Built-in approval store](connectors-workflows-operations.md#built-in-approval-store).

## Decision (resolves #235): opt-in default conversation store in canonical

#235 reopened the question of whether canonical should ship a default conversation
session store so that zero-store installs work out of the box. After weighing a
separate companion package against an in-canonical option, the maintainers
(@chubes4, @lezama) chose to ship the default conversation store **inside canonical,
dormant behind an opt-in filter** rather than as a separate package.

Rationale:

- **One package to consume.** A consumer enables the store with a single filter —
  `add_filter( 'agents_api_enable_default_conversation_store', fn() => 'table' )` —
  instead of installing and version-tracking a second tiny plugin.
- **No CPT shipped to every site.** The store registers nothing unless opted in. A
  vanilla install still has no `agents_api_session` post type and still returns the
  no-store error, so the contracts-only default — and the WordPress core landing path
  (#77) — is preserved at runtime. An off-by-default dormant class is a far smaller
  core-review concern than a mandatory session post type.
- **Fallback only.** When enabled, the store registers on `wp_agent_conversation_store`
  at low priority (5), so any host store registered at the default priority wins.
  Products with custom backends can keep their own stores and never enable this.

Implementation: `WP_Agent_Cpt_Conversation_Store`
(`src/Transcripts/class-wp-agent-cpt-conversation-store.php`), wired by
`src/Transcripts/register-default-conversation-store.php`. It is a `wp_posts` +
`wp_postmeta` store (no custom tables) generalized from the
[`lezama/openclawp`](https://github.com/lezama/openclawp/blob/main/includes/class-openclawp-conversation-store.php)
reference. openclawp's store is user-keyed only; the canonical store additionally
implements `WP_Agent_Principal_Conversation_Store` so non-user principals
(audience/token) work without a custom backend — the int-user methods delegate to the
`_for_owner` variants.

Transcripts are stored as JSON in `post_content`, encoded without raw `<`, `>`, `&`,
quote, or backslash characters so the save-time KSES pass (requests without
`unfiltered_html`, such as anonymous chat, connector, and cron runs) cannot alter them.
A row whose transcript cannot be decoded is returned with `messages` set to `null`
and `messages_error` set to `agents_conversation_transcript_undecodable`, so callers
never treat it as an empty history and overwrite it.

Session posts are not reachable through post capabilities: every primitive capability
of the post type maps to `do_not_allow`, and the type is excluded from exports. Read
and change sessions through the session abilities, which authorize the session owner.

Retention/cleanup is intentionally not shipped: it stays a consumer responsibility so
the substrate does not become a product runtime.

### Table backend (#614)

The filter selects one of two built-in backends by name, and `'table'` is the default
on sites with agents. Any other value, including `true`, registers no store.

| Value | Store | Storage |
|---|---|---|
| `'posts'` | `WP_Agent_Cpt_Conversation_Store` | `agents_api_session` posts + post meta |
| `'table'` | `WP_Agent_Table_Conversation_Store` | per-site `{$wpdb->prefix}agents_api_sessions` and `{$wpdb->prefix}agents_api_session_messages` tables |

The table backend keeps agent transcripts out of `wp_posts`. Content restores, sync
and stats tooling that read posts then leave sessions alone, and transcripts are plain
JSON columns with no KSES pass. It honors the same contracts, return shapes,
undecodable-row result and fallback priority as the post-type store. Its schema is
installed through `dbDelta` only when the table backend is selected or used by default, and is tracked by the
`agents_api_sessions_schema_version` option. The lock is one conditional `UPDATE`.

On upgrade from longtext transcripts, new sessions use message rows immediately.
`get_session()` and `read_messages()` serve legacy transcripts without writing. Legacy
pages use the same cursors and stable item IDs as the migrated rows. Updating or
appending to a legacy session converts only the session being written, in the same
transaction as the caller's write. Schema installation doesn't drain the backlog.

By default (`'agents-api'`), WP-Cron migrates legacy transcripts in leased batches.
A host with its own background runner can take over before `init`:

```php
add_filter( 'agents_api_conversation_store_migration_owner', static fn() => 'my-host' );
```

Any value other than `'agents-api'` disables Agents API scheduling and makes any
already queued drain a no-op. The host is then responsible for running the migration
and retiring the legacy column. On each site using the table backend, use
`WP_Agent_Table_Conversation_Store::legacy_transcript_status()` to inspect
`{remaining, legacy_column}` without writing. Call `migrate_legacy_transcripts( $limit )`
from the background runner, not from a page request. It returns
`{migrated, remaining, complete}` or `WP_Error`, processes at most `$limit` sessions
(capped at 100), and drops the legacy column only after the backlog is empty.
Calls are safe to repeat; `complete` means the column is gone. For a manual drain,
repeat `wp agents sessions migrate-messages [--batch-size=<number>]` until it reports
completion. The CLI uses the same API regardless of ownership.

Selecting `'table'` also moves sessions saved by the `'posts'` backend, the way plugin
schema upgrades converge on the first load after a deploy. On `init`, while the table
store is the active conversation store, each request moves one batch of session posts
(20). Each session is copied, read back, compared (allowing the table to assign IDs
to unkeyed items), and only then is its post deleted. The `agents_api_sessions_migration` option holds the last processed post ID
and becomes `'done'` once nothing is left, so afterwards each request pays one
autoloaded option read. A post that fails to migrate is left in place and skipped.

`wp agents sessions migrate --from=posts --to=table [--dry-run]` runs the same move
in one pass, including posts the batches skipped, and refuses unless the table store
is active. There is no fallback reader.

### Main conversations in native channels

`agents/create-conversation-session` with `main: true` and a channel `session_owner`
returns the channel’s main conversation as `session`. The first request creates it;
requests that arrive together get the same session. The caller must be able to post
in the channel. The main conversation has a generated ID and no assigned agent or
parent session. It belongs to the workspace where it was first created, and it can’t
be moved. If it’s deleted, the next request creates a new one. Connector channels
keep their own conversations and don’t accept `main: true`.

`agents/get-channel` and `agents/list-channels` return `main_session_id`, or `null`
if there’s no main conversation. `agents/list-conversation-sessions` leaves it out
unless `include_main: true` is passed. Message searches still find it and mark its
hits with `is_main: true`.

Posting, membership, response policy, and pausing work as in other channel sessions.
By default, bots answer in the main conversation. When a channel's `threads` is
`per-message`, a message sent with `agents/chat` stays in the main conversation and
the bot runs in a thread that starts with a copy of that message. `session_id` is
the thread and `message_session_id` is where the message was posted. The bot is
chosen as for a new conversation, not based on what it answered earlier in the main
conversation. If nobody answers, the message stays in the main conversation without
a thread.

`agents/create-channel` and `agents/update-channel` accept `threads`: `none`
(the default; bots answer in the main conversation), `per-message` (each answer gets
its own thread), or `existing-only` (bots only answer in threads). Set it to `null` to inherit the parent channel’s
setting, then the site option `agents_api_default_threads`. Channel reads return
the local `threads` value and the `effective_threads` value. Existing threads,
direct chats, and connector channels keep their usual routing.

`agents/open-direct-channel` takes `member` (`user:<id>` or `agent:<slug>`).
Signed-in team members can open a private channel with another teammate or an
agent they can chat with. Opening from either side reuses the same channel. Its
pair, name, and visibility are fixed, and its agent answers in the main
conversation. Mentions cannot add other agents or make them answer. Open, get,
and list results include the other member as `direct_member` (`member`, `name`,
`avatar_url`), or `null` for channels not opened this way.

`agents/delete-channel` takes the native channel’s local `id` and returns
`{ "deleted": true }`. The creator or a site manager can delete an ordinary
native channel; agent tokens cannot. Neither member can delete a fixed direct
channel between people. A person can delete their direct channel with an agent.
Delete sub-channels first. Bridged channels are managed on their platform
and are refused with `agents_channel_bridged`.

Deletion removes the main conversation, threads, messages, follows, members,
pauses, invites and participants. It commits conversation batches and removes the
channel row last, so retry the same call if cleanup is interrupted. In-flight
turns cannot save to deleted conversations, and queued replies to them are dropped.

#### Start a thread from a message

`agents/create-conversation-session` takes the main conversation’s ID as
`parent_session_id` and the message’s `id` as `origin_item_id`. Anyone who can post
in the channel can start the thread, even on someone else’s message. Messages in
other threads or in connector channels can’t start threads. An optional `title`
sets the new thread’s display title; otherwise it starts untitled like other
sessions.

The thread belongs to the same channel and starts with a copy of the message,
including its author, attachments, and time. The original stays in the main
conversation. Copying it doesn’t run a bot or send another notification. Each
message has at most one thread: repeated or overlapping requests return the
same thread, and a new request can recreate it after deletion.

`agents/get-conversation-session` adds a `thread` summary to each message on the
main conversation’s page that has a thread. The summary has `session_id`,
`title`, `message_count`, and `last_activity_at`. Both this summary and native
channel thread listings also return:

- `last_message`: the latest text reply’s `message_id`, `role`, `author`, plain-text
  `preview` (up to 200 characters), and `created_gmt`. It is `null` if there is no text
  reply. The copied original is never the preview.
- `participants`: up to five distinct people or agents who wrote text in the thread,
  latest first. The original author counts; tool calls and other non-text items do not.

Both come from the thread’s first item and its last 50, so a long thread costs no
more than a short one.

Authors use the same fields as mention results (`author_id`,
`author_display_name`, `author_is_bot`, and `agent_slug`, when present). Both
fields are left out for threads the reader can’t open. On the main conversation,
an agent gets them only for threads it started. For threads the reader can open,
the summary also includes `active_agents`, `next_agents`, `activity`, and
`waiting_agents`, with the same meaning as in `agents/list-conversation-sessions`.
These fields describe work in the thread, not in the main conversation.

Stores without message threads may omit the thread fields. Reading or listing a
message thread returns `parent_session_id` and `origin_item_id` so the original
message can be found again.

#### Send a message during an agent turn

`agents/send-message` takes `message`, an `idempotency_key`, optional structured
`mentions`, and exactly one target: a native `channel_id` or a channel
`session_id` on this site. The runtime binds `run_id` to the calling turn; the
model does not choose it. The ability refuses unknown or ended turns and turns
belonging to another agent. It does not post to bridged or fixed direct channels.

A channel target posts in the main conversation. Set `start_thread: true` to
start a thread from the post, with an optional `title`. Both the agent and the
asking person need posting access before anything is created. The agent needs
target membership or must be the thread's assigned agent. The person must be
able to chat with every mentioned agent. The post shows the agent as author and
records the asking person separately as `metadata.acting_user_id`.

Normal channel response rules and pauses apply. Responders act for the original
person, keep their tool limits, and run one hop deeper. The mention depth limit
counts across conversations. The sending agent can mention itself in another
conversation, including a new thread. If the hop limit prevents replies, the
post still stays in the target, and the origin conversation shows a short notice.

The receipt contains `session_id`, `message_id`, and `responders`. When a thread
starts, `session_id` identifies the thread and `message_session_id` identifies
where the original post lives. Reusing a key within the same run does not post
again. When a reader can also read the origin conversation, the post includes
`metadata.origin` with its `session_id`, `agent`, and `run_id`.

A successful send also appends one generic system notice to the source
transcript. Replaying the key adds no notice. Readers who can open the
follow-up conversation see `metadata.sent` with `session_id`, `message_id`,
`run_id`, and `agent`. The session is the thread if one started, otherwise the
target conversation; the run is the sending turn. Other readers see only the
generic text. The notice triggers no turn or unread notification and never
appears as a preview or participant contribution. `message_count` includes it,
like every other transcript item.

The sending agent gets one turn back in the origin conversation after its own
turn and all the work it starts end, including hand-offs and runs that fail or
are cancelled. A send with no responders does not cause a callback. The agent
can decline if it has nothing more to do. The callback respects current access
and pauses. Target replies appear in prompt context, not in the origin
transcript. The context warns the agent not to repeat private details when
someone in the origin can't read a target.

#### Discover where an agent can send

`agents/list-send-targets` uses the same running turn and posting permissions as
`agents/send-message`. It takes no run ID or claim token from the model and does
not create conversations. Bridged and fixed direct channels are excluded.

Each entry in `channels` includes `channel_id`, `name`, `parent` (or `null`),
`session_id` for the main conversation (or `null`), and `paused`. The parent name
is omitted when the asking person cannot read the parent. `agents` contains
`{slug, label}` pairs for agents the person can chat with, including the sender
when permitted. `threads` contains `{session_id, title, last_activity, paused}`
entries, newest first. Paused targets still accept posts; the pause affects replies.
If only a thread is available, its channel is shown for context with
`channel_target: false` and `session_id: null`.

Optional `search` matches channel names and thread titles, case-insensitively. A
channel name match includes its recent sendable threads; otherwise only matching
threads are shown. `limit` defaults to 50 channel entries and accepts up to 100.
Use `next_cursor` as `cursor` when `has_more` is true. The `threads` input defaults
to 10 per channel and accepts 0–50; `has_more_threads` marks truncated thread
lists. Setting `threads` to 0 skips thread discovery.

#### Follow a thread

In native channels, you follow a thread when you start it, post in it, or are
named in a structured user mention in a new post. The author of the original
message also follows when a thread is started from it, including when a bot
starts the thread to answer. Copying the original message does not count as a
new mention.

`agents/set-thread-following` takes `session_id` and `following` (`true` or
`false`) and returns `is_following`. You must be signed in and able to read the
thread. After you unfollow, a new post by you or a new mention of you can follow
it again. Resending the same message ID does not count as a new post.

`agents/list-conversation-sessions` reports `is_following` on native channel
threads. Pass the channel as `session_owner` and set `followed_only: true` to
list just the threads you follow, newest activity first. `limit` and `offset`
apply after filtering. Posting updates `last_activity_at`; following and
reading do not. Following does not change membership or access. If you lose
access to the channel, its threads no longer appear in your list.

Each thread in a `followed_only` list also has `active_agents` and `next_agents`,
as in `agents/get-conversation-session`. When both are empty, an agent’s
`last_message` is finished, so a client can alert people about it.

#### Find conversations shared directly with you

With the table store, pass `added_only: true` to `agents/list-conversation-sessions`
without a `session_owner`. It returns the usual summaries for conversations
in the requested workspace that you were added to directly and can still read,
newest activity first. Summaries identify the channel by `owner_type` and
`owner_key` when applicable. Conversations in channels you can already read are
left out, so an app can show the extra conversations separately without duplicates.
`limit` and `offset` apply after filtering. Agent tokens get an empty list.
Removing your membership or deleting the conversation takes it off the list.

### Conversation members (#641)

`agents/list-members` takes `scope: {type: "session" | "channel", id}` and
returns `members` in order. A thread uses its own channel ID. For a session
outside the default workspace, pass `workspace` as with the session abilities.
Each member has a `name` when the site knows it, and an `avatar_url` when it has
one: the agent's `icon_url`, or the person's WordPress avatar (Gravatar unless
the site changes it) while the site shows avatars. An agent's `policy` is what
applies here, and `overrides` holds the fields set at this scope, when there are
any. To change one field, send the `overrides` back with that field changed, so
the others keep inheriting. `policy_source` maps each field present in `policy`
to `session`, `thread` (a child channel), `channel`, `site` (the agent's site
default), `site_policy` (the site's option/filter), `starter`, or `builtin`.
Use it to distinguish a local override from “Same as everywhere.” It describes
only the effective policy for members of the requested roster, not a list of
stored defaults. `can_update` says whether the caller can use `agents/update-member`
here.

For sessions and channels, `inherited` is `false` when the member was set at the
requested scope, even if that entry has no policy overrides. It is `true` when
the member comes from a broader scope or is present by default. You can only
remove entries set at the requested scope. The list follows conversation read
access; recorded connector participants do not become members automatically.

To list the site team and bots, pass `scope: {type: "site"}` with no `id`.
Only signed-in team members can read this list. Belonging to a channel is not
enough, and agent tokens cannot read it. The team includes people who can read
the site and either can edit posts or have been given the team capability.
An explicit denial of the team capability keeps a person off the list.

People are sorted by display name, then bots by label. Only bots you can chat
with are listed. Entries use the same `member`, `name`, and `avatar_url` fields,
but have no `policy`, `policy_source`, or `inherited`. `pause` is `null`. For site
managers, `can_update` is `true` and each agent with a site default has it in
`overrides`. Everyone else gets `can_update: false` and no defaults. Use `limit` (default 50, maximum 100) and `offset` (default 0) to page
through the list. If `has_more` is true, add the number of entries returned to
`offset` for the next page.

Conversation owners and site managers (`manage_options`) can call
`agents/update-member` with a session or channel scope, a `member` (`agent:<slug>` or
`user:<id>`) and an `operation`. `set` adds the member or replaces its local
policy overrides without changing its position; omit `policy` to inherit every
field. `remove` deletes the local row. User entries have no response policy;
`user:<id>` entries on the effective roster grant read and append access, not
management access. Removing the entry revokes that grant. Owners and observed
channel participants keep their existing access.

Removing someone from the site, or deleting their account, takes them out of its
channels and conversations. They can no longer manage channels they created; site
managers still can. Adding them to the site again doesn't bring any of it back.

A thread has its channel's members plus its own. A channel with members of its own
doesn't take in its parent's, so a sub-channel can be private. The agent a session
was started with is always a member. To silence an agent that comes from the
channel or started the session, set `respond: never`. For each agent, the flat
policy fields (`respond`, `who`, `start`, `continue`, `join`, `other`, `agents`, `criteria`) inherit
independently from session → thread → channel → agent site default →
`agents_api_default_response_policy` option/filter → built-in defaults. To clear
channel overrides while keeping the member, `set` with an empty `policy` (or
omit it). Built-ins use `respond: mention`. The starter and fixed direct chats
keep their existing behavior and do not use the agent site default: the starter
uses `respond: always` unless a conversation, thread, or channel overrides it.
Adding a member never changes how another one answers.

On the table backend, site managers (`manage_options`) can call
`agents/update-member` with `scope: {type: "site"}` (no `id`), an `agent:<slug>`
`member`, and `operation: "set"` with a sparse `policy`. This replaces that
agent's entire site default. Clear it with `operation: "remove"` without a
policy, or with an empty `set`. Agent tokens cannot make either change. The
setting only applies where the agent is already a member; it doesn't grant
access or add entries to any roster. Deleting the agent removes the default.
The corresponding WP-CLI command is `wp agents members update --site` with
`--member` and either `--policy` or `--remove`.

`continue: addressed` lets a person keep talking to the agents they last mentioned
in this conversation, even with `respond: mention`. An unmentioned follow-up goes
to those agents in roster order, provided they are still members and the person
can chat with them. Each person's latest structured mention is tracked separately;
mentions from agents do not count, and mentioning only people clears the earlier
agent addressees. A thread includes its origin message but not the rest of the
parent conversation. A new conversation or thread still needs a mention, including
each new post in a per-message channel's main conversation. Audience restrictions,
`respond: never`, and pauses still apply.

`criteria` says in plain words which messages the agent should answer, such as
"Questions about events or venues" (up to 1,000 characters). It makes the agent
judge each message (`continue: judge`) unless `continue` is set. An agent judges
when another person has spoken or another agent would answer the same message. It
doesn't when it's mentioned, or alone with one person: then it answers.

`agents` sets what a message from another agent can trigger: `mention` (the
default) answers only when this agent is mentioned, `message` answers any agent
message that otherwise passes `respond`, `who`, and `continue`, and `never`
ignores agent messages even when mentioned. For example, an editor with
`respond: always`, `agents: message`, and `who: ["agent:writer"]` reviews every
reply from the writer agent.

On an explicit roster, `agents/chat` uses the message author, prior transcript
authors, and structured `mentions: [{type, id}]` to choose responders. The A2A
send path takes mentions from `message.metadata.mentions`. Without an explicit
roster, the required `agent` handles the turn, unless the message mentions
another agent the sender may chat with. Then the mentioned agents answer, and
they join as `respond: mention`, while the session's own agent keeps answering. Clients send
mentions and never call a mentioned agent's address themselves.

Routed chat appends the incoming message once and returns ordered `responders`
with `agent_slug`, `run_id`, and the reply or status. Mentioned agents work at the
same time; see [chat run control](connectors-workflows-operations.md#chat-run-control).
An empty list with
`message_appended: true` means the message was kept as context without an answer.
Runtimes receive `_agents_routed_turn: true`: use the stored transcript rather
than appending the inbound message again. Return a `reply` (optionally with
structured `mentions`), or append replies through the claim-bound transcript
write ability with `metadata.mentions`. For a turn marked `judge: true`, a
runtime can return `declined: true` without writing a reply. `judge_criteria`
holds the agent's `criteria`, or an empty string. The default chat handler does
this, so agents that run on the site's own AI provider need nothing more.

### Organization homes (#806)

A WordPress site can be the home of an organization. `agents/get-organization`
returns `{ organization: { name, sites } }` to signed-in site team members, or
`{ organization: null }` if no organization has been set. Having agents or
channels does not make a site an organization home.

Administrators with `manage_options` can call `agents/update-organization` with
`name`, `sites`, or both. A non-empty name is required to create the organization;
omitted fields keep their saved values. The list accepts up to 100 HTTP(S) URLs.
Duplicates and the home's own URL are omitted. A site can be listed by several
organizations; listing it grants no access and does not notify it. Send
`{ organization: null }` to remove only the setting, leaving agents, channels
and conversations untouched. Updates return the same shape as reads. Agent
tokens cannot use either ability.

### Pausing agents in a conversation (#693)

`agents/pause-conversation` stops every agent from answering in a session or
channel, and `agents/resume-conversation` undoes it. Both take the same `scope`
as `agents/update-member` and return `pause`: the pause that applies now
(`scope`, `paused_by`, `paused_at`) or `null`. `agents/list-members` returns it
too. Pausing a channel covers its threads, so a resumed thread can still be
paused by its channel.

Anyone who can post in a session can pause or resume it. Pausing a channel takes
the right to manage it, and agent tokens can do neither.

While paused, messages are saved and nobody answers, even when mentioned.
`agents/chat` returns no `responders`, `message_appended: true` and
`paused: true`; A2A clients find the same fields in the task's metadata. A turn
that is already running finishes, and agents waiting behind it don't start. Use
`agents/cancel-chat-run` to stop the running one. Resuming doesn't answer earlier
messages; agents see them in the history of the next turn. To silence one agent,
set its policy to `respond: never`.

### Routed runs

Queued runs must reach a terminal status, or report `waiting_for_agent`, before
the next responder starts. A waiting run doesn't hold up the chat; see
[Agents that can't be reached](connectors-workflows-operations.md#agents-that-cant-be-reached). A
completed reply can trigger more agents through structured mentions or their
`agents: message` policy. Each user message allows at most three agent-triggered
hops; the `agents_chat_mention_depth_limit` filter (which receives the chat input,
so it can vary per conversation) changes the limit. Later agent replies are kept
as context and not dispatched. Routed runs record their hop count in
`metadata.hops` (0 for a direct answer to the user).

An agent that calls on others by name hears back once, when all of them are done.
They don't have to mention it. When none of them does, its turn is a judged one, so
it can decline if the answers were all it needed. That turn counts as a hop.

### Superseded direction

An earlier resolution favored a separate `wordpress/agents-api-default-stores`
companion package (and the conversation-store error briefly pointed at it). That was
superseded by the opt-in-in-canonical decision above for the consumption + maintenance
reasons listed. The memory-store sections below remain a valid future companion
candidate **if** their dependency surface ever justifies a separate package; the
conversation store does not.

### Access grants (#704)

Agent access grants also have a built-in store. Unlike the conversation store it is on
by default, because grants, revokes and invites need one to work. It creates its table
with the first grant. See
[Access storage](auth-consent-context-memory.md#access-storage).

## Boundary

| Stays in `Automattic/agents-api` | Belongs in the companion package |
| --- | --- |
| `WP_Agent_Memory_Store` | Guideline-backed memory store implementation |
| Memory value objects and metadata contracts | Markdown-file-backed memory store implementation |
| `WP_Agent_Conversation_Store` | CPT-backed transcript session store implementation |
| `WP_Agent_Transcript_Persister` | Wiring helpers that adapt default stores into consumer loops |
| `WP_Agent_Workspace_Scope` | Store-specific schema/bootstrap routines |
| `WP_Guidelines_Substrate` polyfill and capability constants | Store-specific migrations, retention defaults, and indexing policy |

The companion package should require `agents-api`. `agents-api` must not require, import, autoload, or feature-detect the companion package.

## Proposed Package Shape

Working package name: `wordpress/agents-api-default-stores`.

Working WordPress plugin slug: `agents-api-default-stores`.

Suggested source layout:

```text
agents-api-default-stores/
+-- agents-api-default-stores.php
+-- composer.json
+-- README.md
+-- src/
|   +-- Memory/
|   |   +-- GuidelineMemoryStore.php
|   |   +-- MarkdownMemoryStore.php
|   +-- Transcripts/
|   |   +-- CptConversationTranscriptStore.php
|   +-- Runtime/
|       +-- StoreBackedTranscriptPersister.php
+-- tests/
    +-- guideline-memory-store-contract-smoke.php
    +-- markdown-memory-store-contract-smoke.php
    +-- cpt-transcript-store-contract-smoke.php
```

The class names above are placeholders for the companion repository. They are not canonical `agents-api` classes.

## Store Responsibilities

### Guideline Memory Store

- Implements `AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Store`.
- Uses `WP_Guidelines_Substrate::POST_TYPE` and related constants as its storage substrate.
- Persists supported `WP_Agent_Memory_Metadata` fields as post meta or taxonomy data where appropriate.
- Honors `WP_Agent_Memory_Scope` identity dimensions without adding product-specific vocabulary.
- Defers capability semantics to the guideline substrate and WordPress capability checks.

### Markdown Memory Store

- Implements `AgentsAPI\Core\FilesRepository\WP_Agent_Memory_Store`.
- Encodes `WP_Agent_Memory_Scope` into deterministic filesystem paths owned by the companion.
- Documents path encoding as companion policy, not substrate policy.
- Supports compare-and-swap writes when the backing filesystem state can provide stable content hashes.
- Declares unsupported metadata fields through `WP_Agent_Memory_Store_Capabilities` instead of silently dropping them.

### CPT Transcript Store

- Implements `AgentsAPI\Core\Database\Chat\WP_Agent_Conversation_Store`.
- Stores transcript sessions in a companion-owned CPT or table chosen by the companion.
- Preserves `WP_Agent_Workspace_Scope`, `user_id`, `agent_slug`, title, metadata, provider, model, `provider_response_id`, timestamps, and pending-session dedup fields from the contract.
- Leaves chat UI listing, read state, retention scheduling, and analytics outside the generic store unless a future contract promotes them.

## Interop Tests

Each companion store should include a contract smoke test that imports `agents-api` as the ground truth and asserts:

- The implementation satisfies the canonical interface.
- Required methods return the canonical value objects or arrays described by the interface.
- Unsupported metadata fields are declared through capabilities/results.
- Workspace scope is preserved across write/read/list or create/read/update flows.
- Store-specific bootstrap can run without requiring a product plugin.

`agents-api` should not copy those implementation tests. Its own tests should continue to prove that the contracts load and remain backend-neutral.

## Extraction Sequence

1. Create the companion repository only after maintainers approve issue #78.
2. Add the package skeleton, plugin bootstrap, README, and test harness.
3. Extract the three concrete implementations from current consumers into the companion with no behavior changes beyond namespace and dependency wiring.
4. Add interop smoke tests against the canonical interfaces in `agents-api`.
5. Update each consumer in a focused PR to require the companion and delete its local duplicate stores.
6. Revisit schema, retention, and indexing policy in the companion after both consumers are using the extracted package.

## Open Decisions

- Whether the markdown-backed store should remain in the same companion package for v1 or split once its dependency surface diverges.
- Whether companion versioning should semver-lock to `agents-api` minor versions or declare a looser compatibility floor.
- Whether the guideline capability defaults should use the substrate's custom capability map or WordPress post capabilities; this should be decided in `agents-api` only if the substrate contract needs to change.
