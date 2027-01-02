# Connectors, Workflows, and Operations

This page documents the external-client, workflow, routine, transcript, approval, and operational contracts that let consumers connect Agents API to real transports and background execution while keeping product behavior outside the substrate.

Source evidence: `src/Connectors/*`, `src/Workflows/*`, `src/Routines/*`, `src/Transcripts/*`, `src/Approvals/*`, existing docs in `docs/external-clients.md`, `docs/bridge-authorization.md`, `docs/remote-bridge-protocol.md`, `tests/connectors-smoke.php`, `tests/remote-bridge-smoke.php`, `tests/webhook-safety-smoke.php`, `tests/workflow-*.php`, `tests/agents-workflow-ability-smoke.php`, `tests/routine-smoke.php`, `tests/approval-*.php`, and `tests/conversation-transcript-lock-smoke.php`.

## External clients and direct connectors

`AgentsAPI\AI\Connectors\WP_Agent_Connector` is the abstract base class for WordPress-hosted messaging connector plugins. It maps external surfaces such as Slack, Telegram, Discord, WhatsApp, email, or local relays onto the canonical chat ability contract.

The job-side connector pipeline is:

```text
validate inbound payload
-> extract message text
-> look up external conversation session
-> on_processing_start()
-> run agents/chat ability
-> on_processing_end()
-> persist returned session_id
-> deliver assistant replies or errors
-> on_complete()
```

Subclasses provide transport identity and I/O:

| Method | Responsibility |
| --- | --- |
| `get_external_id_provider()` | Stable provider/connector id such as `slack` or `telegram_bot`. |
| `get_external_id()` | External conversation/thread id, or `null` when isolation is unavailable. |
| `get_client_name()` | Human-readable lowercase client name for context. |
| `extract_message( array $data )` | Convert transport payload into user text. |
| `send_response( string $text )` | Deliver assistant text. |
| `send_error( string $text )` | Deliver processing errors. |
| `get_job_action()` | Async job hook used by `receive()`. |

Optional overrides include `validate()`, `on_processing_start()`, `on_processing_end()`, `on_complete()`, `extract_attachments()`, `extract_external_message_id()`, `get_room_kind()`, `get_connector_id()`, `client_context_source()`, and `send_notification()`.

`handle()` runs the agent under the connector's explicit identity instead of the ambient WordPress user: it switches to no user (or to the acting user of the principal returned by the overridable `get_execution_principal()`, which is also passed to the chat ability as `principal`) and restores the previous user afterwards. This applies to both the scheduled job and the inline path used when `get_job_action()` is empty. Hosts authorize connector turns through the `agents_chat_permission` filters or a connector principal.

`WP_Agent_Connector::SILENT_SKIP_CODE` lets validation drop well-formed but intentionally ignored events, such as self messages or allow-list misses, without sending a user-facing error.

## Canonical chat payload

`build_chat_payload()` dispatches to the ability selected by the `wp_agent_connector_chat_ability` filter, defaulting to `AGENTS_CHAT_ABILITY` / `agents/chat`.

Representative input:

```php
array(
	'agent'          => 'example-agent',
	'message'        => 'Hello from Slack',
	'session_id'     => 'previous-session-id-or-null',
	'attachments'    => array(),
	'client_context' => array(
		'source'                       => 'connector',
		'connector_id'                 => 'slack',
		'client_name'                  => 'slack',
		'external_provider'            => 'slack',
		'external_conversation_id'     => 'opaque-thread-id',
		'external_message_id'          => 'opaque-message-id',
		'room_kind'                    => 'dm',
	),
)
```

The connector can consume either a single `reply` or assistant `messages` from the ability result. It stores a returned `session_id` before sending replies so delivery failures do not lose session continuity. `agents/chat` also exposes a canonical `run_id`; runtimes receive a generated `run_id` in the input when callers omit one, and responses include that same ID unless the runtime returns its own.

Agents API registers a default `agents/chat` runtime as a fallback at `wp_agent_chat_handler` priority 1000. The fallback resolves provider and model from the chat input first, then from the registered agent's default config, and returns a validation error when either value is missing. Consumer runtimes normally register their own handler at the default priority 10, so they win before the fallback runs.

## Chat run control

Each agent has at most one active run in a session. Different agents can work in the same session at the same time. A run started without an agent has the session to itself.

Agents mentioned in a message start together. A runtime that accepts a turn and answers later (`status: queued`) works alongside the others; a runtime that answers within the request is called in order. Agents that answer because of their response policy, without a mention, take turns so that each can see the replies before its own.

An agent can call on several others in its reply. When one of them calls it back, it waits until all of them are done, and then answers once. A message from a person does not wait for that.

For `agents/send-message`, run control waits for the sending run and all target
runs and waiting turns, including hand-offs. It admits one callback per sending
run in the origin conversation. The callback waits for a busy agent and uses
its sending turn's depth, asking principal, and tool limits. The
`agents_chat_send_callback_limit` filter defaults to 10 callbacks per person
message across the chain. The origin shows a notice when this limit or the
mention depth limit stops work.

The callback reads bounded replies and run outcomes as prompt context, not as
transcript messages. It omits targets that are deleted or that the asking person
can no longer read. It does not start if every target is unreadable, deleted or
paused, if the person cannot post in the origin, or if the origin is paused or
deleted. External runtimes receive the
section in `context_sections`. They can also compose it with
`wp agents chat-context --agent=<slug> --session-id=<id> --run-id=<id> --claim-token=<token>`.
A host that knows which claimed turn its runtime is working on can return it from
the `agents_api_current_chat_claim` filter instead: `run_id`, `token` and an optional
`workspace`, for the given agent slug and session ID. Chat context then includes the
section without the options, and `WP_Agent_Ability_Dispatcher::dispatch_for_model()`
binds the abilities the agent calls to that turn. Return only a claim the host was
handed, never one from ability input. Agents API checks it against the run.

In a routed conversation, a message for a busy agent is appended at once. Unless the runtime [claims it as input](#queued-run-input), its turn starts when that agent's run ends or starts waiting for its agent, including after cancellation. Ordinary unclaimed messages waiting for the same agent are answered in one turn. Send work and callbacks keep their own routing context. If every selected agent is busy, `agents/chat` returns `session_id`, `queued: true`, `message_appended: true`, and an empty `responders` list, with no `reply` or new `run_id`. Synchronous REST and JSON-RPC return HTTP 202; JSON-RPC puts the receipt flags in the submitted Task's metadata. If some of them could start, `responders` lists those.

Waiting turns are separate from `agents/queue-chat-message`, which sends input to one active run. Use `agents_chat_pending_message_limit` to change how many turns can wait for one run (default 20). A full queue, and a second message to a busy agent in a session that isn't routed, return `409 agents_chat_run_session_busy`.

Agents API owns the generic run-control ability contracts and default run-control storage. Every `agents/chat` run receives a `run_id`, stores status when a session is known, accepts best-effort cancellation, and accepts queued follow-up messages. Runtimes may override the hooks below only when they can provide stronger behavior such as immediate provider aborts or a custom queue worker.

| Ability | Purpose | Runtime hook |
| --- | --- | --- |
| `agents/get-chat-run` | Return status for a known chat run. | `wp_agent_chat_run_status_handler` |
| `agents/cancel-chat-run` | Request best-effort cancellation for a known chat run. | `wp_agent_chat_run_cancel_handler` |
| `agents/list-chat-run-events` | Return lifecycle/event pages for a known chat run. | `wp_agent_chat_run_events_handler` |
| `agents/queue-chat-message` | Accept a next user message while a session has an active run. | `wp_agent_chat_message_queue_handler` |

Clients can expose status, Stop, and Queue controls whenever these canonical abilities are available and the caller has permission for the selected agent. The default handlers preserve safe behavior for synchronous runtimes; runtime-specific handlers are enhancements, not prerequisites.

The default run-control state is bounded. Client-supplied run ids (`run_id`, or the legacy A2A 0.3 JSON-RPC `params.id`; A2A 1.0 task ids are always server-generated) must be 1-128 characters of `[A-Za-z0-9_.:-]` and are rejected before any state is written. Terminal runs and their events are evicted after one day and beyond the 100 most recent. Send runs stay findable while their work is open. Temporary routing holds expire if a process stops before releasing them. The default queue only accepts messages for a non-terminal run, caps each item (message, attachments and client context) at 64 KB, a session at 20 queued items and the whole queue at 1 MB, and drops queued items once their run reaches a terminal status. Reserved pseudo-agent ids such as `__wordpress_user__` are never valid `agents/chat` targets.

Run status vocabulary is bounded to `queued`, `running`, `cancelling`, `cancelled`, `completed`, `failed`, `runtime_tool_pending`, `approval_required`, `budget_exceeded`, `stalled`, `interrupted`, and `waiting_for_agent`. The canonical run payload is:

```php
array(
	'run_id'     => 'run_opaque',
	'session_id' => 'session_opaque',
	'status'     => 'running',
	'started_at' => '2026-01-01T00:00:00Z',
	'updated_at' => '2026-01-01T00:00:01Z',
	'metadata'   => array(
		'orchestration' => array(
			'provider'     => 'external-provider-id',
			'run_id'       => 'provider-run-id',
			'event_cursor' => 'provider-event-cursor',
		),
	),
)
```

The status, events, and cancel hooks are the generic external durable-run adapter contract. A host can back them with any durable run provider by returning the canonical payloads above; Agents API normalizes status values, validates required identifiers, applies the existing permission callbacks, and keeps provider-specific state inside metadata. The canonical metadata object is `metadata['orchestration']` with `provider` for the adapter/provider id, `run_id` for the durable provider run id, and `event_cursor` for the provider cursor associated with the latest status or event page. These keys are intentionally generic and do not imply a specific runner, queue, or product.

Event handlers return the same run fields plus an `events` list, `cursor`, and `has_more`. Each event uses `id`, `type`, `created_at`, optional `message`, and opaque `metadata`. The returned `cursor` is the client polling cursor for the next `agents/list-chat-run-events` call; adapters can mirror a provider-native cursor in `metadata['orchestration']['event_cursor']` when the provider cursor differs from the public cursor.

### External durable-run bridge

An external orchestration bridge should call its own in-process adapter or service client for its provider-native durable run status, then return the canonical Agents API run-control shape. Agents API does not shell out to an orchestrator and does not require any orchestrator package dependency; the bridge is just a handler behind `wp_agent_chat_run_status_handler` and `wp_agent_chat_run_events_handler`.

Mapping guidance:

| External status field | Agents API field |
| --- | --- |
| `run.state` | `status`, mapped into the bounded Agents API vocabulary: `queued`, `running`, `cancelling`, `cancelled`, `completed`, `failed`, `stalled`, `interrupted`, or `waiting_for_agent`. |
| `run.id` | `metadata.orchestration.run_id`; keep the client-addressable chat `run_id` unchanged at the top level. |
| `totals` | `metadata.orchestration.totals`. |
| `latest_event_cursor` | `cursor` on event pages and `metadata.orchestration.event_cursor` on status/event payloads. |
| `normalized_events` | `events`, with each item using canonical `id`, `type`, `created_at`, `message`, and `metadata`. |
| `artifact_refs` | `metadata.orchestration.artifact_refs`. |

Example provider-native input shape:

```php
array(
	'schema'              => 'example-orchestrator/run-status/v1',
	'run'                 => array(
		'id'         => 'external-run-1',
		'state'      => 'succeeded',
		'started_at' => '2026-06-25T12:00:00Z',
		'updated_at' => '2026-06-25T12:03:00Z',
	),
	'totals'              => array(
		'events'    => 2,
		'artifacts' => 1,
		'errors'    => 0,
	),
	'latest_event_cursor' => 'provider-cursor-2',
	'normalized_events'   => array(
		array(
			'id'         => 'provider-event-2',
			'cursor'     => 'provider-cursor-2',
			'type'       => 'artifact',
			'created_at' => '2026-06-25T12:03:00Z',
			'message'    => 'Recorded transcript artifact.',
		),
	),
	'artifact_refs'       => array(
		array(
			'id'    => 'artifact-transcript',
			'type'  => 'transcript',
			'label' => 'Transcript',
		),
	),
)
```

Canonical `agents/get-chat-run` output:

```php
array(
	'run_id'     => 'run-chat-1',
	'session_id' => 'session-external-1',
	'status'     => 'completed',
	'started_at' => '2026-06-25T12:00:00Z',
	'updated_at' => '2026-06-25T12:03:00Z',
	'metadata'   => array(
		'orchestration' => array(
			'provider'      => 'example-orchestrator',
			'schema'        => 'example-orchestrator/run-status/v1',
			'run_id'        => 'external-run-1',
			'state'         => 'succeeded',
			'event_cursor'  => 'provider-cursor-2',
			'totals'        => array( 'events' => 2, 'artifacts' => 1, 'errors' => 0 ),
			'artifact_refs' => array(
				array( 'id' => 'artifact-transcript', 'type' => 'transcript', 'label' => 'Transcript' ),
			),
		),
	),
)
```

Canonical `agents/list-chat-run-events` output uses the same run fields, returns provider events mapped into the canonical event shape, sets `cursor` to the latest provider cursor, and repeats that cursor in `metadata.orchestration.event_cursor` when useful. Cancellation stays handler-owned: register `wp_agent_chat_run_cancel_handler` only when the bridge can request cancellation through its durable provider; otherwise Agents API keeps the default local cancellation behavior.

Cancellation is best-effort. A runtime that can abort provider work immediately may do so; a runtime that cannot should mark the run `cancelling` and let its conversation loop stop at the next interrupt check. `WP_Agent_Chat_Run_Control::cancellation_interrupt_message()` builds the message shape expected by `WP_Agent_Conversation_Loop` `interrupt_source` callbacks.

Read abilities return observer-safe run envelopes for non-operators. Stored run state may contain runtime diagnostics, package/workflow selectors, raw refs, provenance, output, or caller metadata for audit/debugging, but `agents/get-chat-run`, `agents/list-chat-run-events`, `agents/get-task-run`, `agents/get-runtime-package-run`, and `agents/list-runtime-package-run-events` redact high-risk keys unless the caller passes the explicit unredacted read gate. Managers keep full access by default; hosts can extend that path with `agents_chat_run_unredacted_read_permission`, `agents_task_unredacted_read_permission`, or `agents_runtime_package_run_unredacted_read_permission` while leaving broad read access observer-safe.

Queued messages return the same run payload plus `queued_message_id` and `position`. Async runtimes can drain queued messages through their worker, cron, or Action Scheduler integration. Synchronous runtimes can expose queued state and require polling or an explicit continue operation in the consuming product; the substrate does not force a background runner.

### Claim-bound chat run writes

When a `wp_agent_chat_handler` routes a turn to an out-of-process runtime, that runtime writes the run and its transcript back through the canonical claim-bound write abilities instead of a parallel contract. `agents/chat` reserves the run before the handler executes and injects an opaque `_agents_run_claim_token` into the handler input; the handler hands the token (with the `run_id` and `session_id`) to its runtime, and the runtime presents the token back as `claim_token`.

A host that runs a turn itself, without calling `agents/chat`, reserves the run with `agents/start-chat-run` and gets `run_id` and `claim_token` back. It is authorized like `agents/chat`, as the current user, and creates the session when `session_id` is new. The run is an A2A task under the same ID, readable with `GetTask` and `agents/get-task`.

These runs have a lease (`lease_seconds`, 900 by default). Each `agents/set-chat-run-status` call renews it. A run still running when its lease lapses ends as `interrupted`, or `cancelled` when cancellation was requested, so a crashed host never blocks the session. A run paused as `runtime_tool_pending` or `approval_required` keeps waiting: starting a run with its `run_id` resumes it under a new claim, and any other new run in the session ends it.

| Ability | Purpose |
| --- | --- |
| `agents/start-chat-run` | Reserve a run for a turn the host runs outside `agents/chat`. |
| `agents/append-chat-run-messages` | Append canonical message envelopes (assistant text, tool calls/results, `input_required`, `approval_required`, notices) to the session transcript. Each appended message receives a stable `id`. |
| `agents/update-chat-run-message` | Replace one previously appended message by its stable `id`, so streamed text is edited in place. |
| `agents/append-chat-run-events` | Append lifecycle events to the stream served by `agents/list-chat-run-events`. The last `rename` event in the batch can replace the claimed run’s empty or default session title with its nonblank, single-line `message` (up to 80 characters). Chosen titles are kept; a failed title update does not undo the events. |
| `agents/set-chat-run-status` | Transition run status (`running` → `completed`/`failed`/`cancelled`, a suspended status such as `approval_required`, or [`waiting_for_agent`](#agents-that-cant-be-reached)). The response always carries `cancelled`, so a status heartbeat doubles as cancellation observation. An optional `reply` is the text the run's A2A task returns. |
| `agents/claim-chat-run-input` | Drain queued user answers and take routed user messages waiting to start a turn for the claimed run's agent. |

Authorization is bound to the run claim: the presented `claim_token` must match the token stored when the run was reserved, so a runtime can only write runs it claimed, for sessions it was handed. A client-supplied `principal` or `session_owner` never grants write access, and the permission callbacks never consult the current user's capabilities. Hosts can veto (never widen) the decision with the `agents_chat_run_write_claim_permission` filter.

To return immediately with an accepted-pending run, an external handler returns the canonical output with `status => 'pending'` and `completed => false`. The dispatcher then leaves the stored run open (`running`) instead of terminalizing it, and the runtime finalizes status later through `agents/set-chat-run-status`. A committed cancellation request still wins over a late success claim, exactly like the in-process finish path.

#### Agents that can't be reached

When an integration can't reach the runtime it hands a turn to, it sets the run to `waiting_for_agent` with `agents/set-chat-run-status`. Deciding that an agent is unreachable is up to the integration. The run lets go of the chat: agents behind it in the chain answer, and new messages are routed as usual. Reporting it again changes nothing. The time limit counts from the first report, even if the agent comes back and drops out again.

When the agent is back:

1. Set the run to `running`. If another run holds the session, this returns `409 agents_chat_run_session_busy` and the run keeps waiting. Try again later.
2. Read the conversation again before handing over the turn, because others may have written since.
3. Write the reply and finish the run as usual. The reply is added at the end, under the agent's own name, and can call on other agents.

A waiting run can't write to the conversation: message writes return `409 agents_chat_run_waiting_for_agent`. Setting it straight to `completed` also needs the session to be free. It can end as `failed` or `cancelled` at any time.

`agents/cancel-chat-run` ends a waiting run as `cancelled` right away. Reporting `waiting_for_agent` on a run that is already `cancelling` ends it as `cancelled` too. After 24 hours the run ends as `failed`, with `metadata.failure.code` set to `agent_did_not_answer` and a message on its `run_finished` event. Like a lapsed lease, this is applied the next time run state is read or written.

Clients see the status on the run and in its events. Its A2A task is `TASK_STATE_SUBMITTED`, with a status message saying the agent is offline.

### Conversation notification events

Listen to `agents_api_conversation_event` with two arguments, `$type` and `$event`. Both the built-in and claim-bound runtimes publish from the transcript append path, after the write commits. Routed messages accepted while a run is active can emit a mention immediately, not when the queue drains. Replaying an appended ID or editing a message in place does not notify again.

- `reply`: an attributed assistant message was appended. The prompting user is excluded unless the run elapsed time exceeds `agents_api_conversation_event_away_seconds` (default 60 seconds).
- `mention`: an appended message carries a structured `user` mention. Plain-text `@` names do not qualify.
- `approval`: a run enters `approval_required`. Only the user owner and readers with `agents_api_approval_capability` (default `manage_options`) are eligible.

Each event contains `type`, `session_id`, `channel` (the same shape as `ListTasks`'s `metadata.channel`, or `null`), `agent_slug`, `message_id`, `run_id`, `preview` (at most 140 plain-text characters), and `recipients` (unique WordPress user IDs with read access). The action is not fired for an empty recipient list or a message whose only recipient wrote it. Delivery and preferences are the listener's responsibility.

### Saved messages

Listen to `agents_api_conversation_messages_saved` to react whenever messages are saved, including a reply that has nobody to notify. It takes one argument, `$event`, and doesn't depend on `agents_api_conversation_event` having listeners or recipients.

- `session_id`: the conversation.
- `agent_slug`: the run's agent when the save knows it, otherwise the conversation's agent, or `null`.
- `run_id`: the run the messages belong to, or `null` when they were saved outside a run.
- `messages`: the `id` and `role` of each saved message. Either is `null` when the stored message has none.

The action fires once per successful commit, so one chat turn usually fires it for the user's message and again for the reply, and a long turn is saved in several commits. Editing a run message in place fires it with that message's ID. A failed save, or replaying IDs that are already saved, doesn't fire it. The event has no message text; load the conversation to read it.

### Queued run input

Listen to `agents_chat_run_input_queued` to wake the runtime when a routed user message starts waiting for its agent or someone answers its question. The action fires after the input is committed and carries only `run_id`, `session_id`, `agent_slug`, and `queued_message_id`. For routed input in an explicit workspace, a second argument carries the workspace scope. Answers always use the built-in queue, so `wp_agent_chat_message_queue_handler` doesn't run for them.

To take input at the next step of a run, call `agents/claim-chat-run-input` with its `run_id`, `claim_token`, and the same `workspace` if explicit. The `messages` list contains queued answers as before, followed by eligible routed messages in arrival order. A routed message has `message_id` (its saved transcript ID, also used as `queued_message_id`), `message` (text), `author_id`, `author_display_name`, and `attachments` (saved HTTP(S) references, not inline data). It is already in the transcript; don't append it again. Only messages routed to this agent in this session can be taken, with the sender's normal access checks. Calls between agents, tool continuations, and messages the agent still has to judge aren't offered.

Claiming is opt-in. Each routed message taken by the runtime replaces only that agent's waiting turn; other responders still run. If the run ends before the claim, or the runtime never calls the ability, the message follows the usual waiting-turn path. The wake action is a hint: it does not reserve or consume anything, and runtimes can also poll without listening.

Listeners run in the request that saved the messages, so hand slow work to a background job. An exception in a listener is swallowed and doesn't affect the save. Code that writes to a conversation store directly, instead of through the abilities or the chat runtime, doesn't fire the action.

## Outbound message dispatch

`agents/dispatch-message` requires `connector`, `recipient`, and `message`. The `connector` is an opaque, product-defined outbound identifier and is also required in the result. The host supplies the sender through `wp_agent_dispatch_message_handler`.

## Session, webhook, and idempotency helpers

Shared connector primitives include:

- `WP_Agent_External_Message`: normalized external message value object for text, connector, provider, conversation id, message id, sender, room kind, attachments, and raw payload.
- `WP_Agent_Connector_Session_Map`: maps `(connector_id, external_conversation_id, agent)` to a session id.
- `WP_Agent_Connector_Session_Store` and `WP_Agent_Option_Connector_Session_Store`: replaceable/default session storage.
- `WP_Agent_Webhook_Signature`: HMAC SHA-256 signature verification helper.
- `WP_Agent_Message_Idempotency`, `WP_Agent_Message_Idempotency_Store`, and `WP_Agent_Transient_Message_Idempotency_Store`: TTL-backed duplicate suppression.

## Remote bridge protocol

Remote bridge clients are out-of-process processes that relay messages between an external surface and WordPress. `WP_Agent_Bridge` is the facade for generic queue-first delivery.

Flow:

```text
register client
-> execute inbound chat through agents/chat
-> enqueue outbound assistant replies
-> remote client polls pending items or receives webhook delivery
-> remote client acknowledges accepted queue ids
```

Public facade methods:

- `set_store( ?WP_Agent_Bridge_Store $store )`
- `store(): WP_Agent_Bridge_Store`
- `register_client( string $client_id, ?string $callback_url = null, array $context = array(), ?string $connector_id = null ): WP_Agent_Bridge_Client`
- `get_client( string $client_id ): ?WP_Agent_Bridge_Client`
- `enqueue( array $args ): WP_Agent_Bridge_Queue_Item`
- `pending( string $client_id, int $limit = 25, array $session_ids = array() ): array`
- `ack( string $client_id, array $queue_ids ): int`

Queued items remain pending until acknowledged. The default store is option-backed; hosts that need custom tables, queues, leases, retention, or multi-worker behavior replace it with `set_store()`.

Bridge authorization is intentionally separate from queue state. Connectors can own service metadata; Agents API owns bridge runtime state and expects consumers to map credentials to client, connector, agent, workspace, and operation scopes.

## Workflow specs and validation

Workflows are deterministic recipes composed of inputs, triggers, and steps. Agents API provides the spec value object, structural validator, step-type registry, in-memory workflow registry, runner, store/recorder interfaces, optional Action Scheduler bridge and branch executor, and canonical abilities. It does not ship a durable workflow runtime, editor UI, product-specific step types, or run-history database.

`WP_Agent_Workflow_Spec_Validator::validate( array $spec ): array` performs structural validation only:

- `id` is required and non-empty;
- `inputs`, when present, must be a map;
- `steps` must be a non-empty list;
- each step needs an `id` and `type`;
- known step types and their field validation come from `WP_Agent_Workflow_Step_Type_Registry` (see below);
- `wp_action` and `cron` trigger shapes are checked;
- forward or unknown `${steps.<id>.output.*}` binding references are reported.

The validator does not check whether referenced agents or abilities exist; the runner handles that at execution time.

### The step-type registry

`WP_Agent_Workflow_Step_Type_Registry` pairs one step type name with its runner handler and its field validation contract, so a type can't validate and then fail at run time with no handler, or vice versa. Built-in types (`ability`, `agent`, `foreach`, `parallel`) are registered lazily on first access — no `init` hook dependency, so the registry behaves identically inside and outside a full WordPress bootstrap.

Register a step type with `register_workflow_step_type( string $type, array $args ): bool`:

```php
register_workflow_step_type(
    'branch',
    array(
        'handler'  => 'my_plugin_branch_step_handler', // callable( array $resolved_step, array $context ): array|WP_Error
        'required' => array( 'condition' ),            // simple non-empty-string required-field check
        'validate' => 'my_plugin_validate_branch_step', // callable( array $step, string $path ): list<{path,code,message}>
    )
);
```

`required` covers the common case (a field must be a non-empty string); write a `validate` callback for anything more specific — shape checks, mutually-exclusive fields, recursion into nested `steps`, etc. Registering an already-registered type keeps the first registration and triggers `_doing_it_wrong` (or the non-WordPress equivalent) — no silent overwrite.

The runner and the reconcile branch resolver (`agents_workflow_resolve_step_handlers()`) both read their handler map from `WP_Agent_Workflow_Step_Type_Registry::handlers()`, so one registration reaches structural validation, execution, and async branch reconciliation — a consumer no longer registers two unrelated filters that can drift apart.

`WP_Agent_Workflow_Step_Type_Registry::types()` is the sole source of truth for known step types. The one-release back-compat filters and constant that used to sit on top of the registry's output were removed in #572; register a step type through `WP_Agent_Workflow_Step_Type_Registry::register()` or `register_workflow_step_type()`.

## Workflow runner

`WP_Agent_Workflow_Runner` executes one `WP_Agent_Workflow_Spec` in order:

```text
start run record
-> validate required inputs
-> resolve bindings against inputs and prior step outputs
-> dispatch step handler
-> record per-step status/output/error/timing
-> short-circuit on failure unless continue_on_error is enabled
-> return WP_Agent_Workflow_Run_Result
```

Default step handlers:

- `ability`: calls a registered Abilities API ability with resolved `args`.
- `agent`: calls the canonical `agents/chat` ability with `agent`, `message`, and optional `session_id`.
- `foreach`: runs nested `steps` once for each resolved item in process.
- `parallel`: fans out either role-scoped `branches` or mapped `items`, collects branch outputs, and optionally runs one aggregator branch.

The default `parallel` handler uses `wp_agent_workflow_step_executor` as its concurrency seam. When an executor is available, it dispatches branches out of band and returns a `_suspend` directive so the run can resume after reconciliation. Agents API ships an Action Scheduler branch executor that is selected when `as_enqueue_async_action()` exists; it enqueues one async action per branch, raises branch-specific Action Scheduler concurrency while branches are in flight, and triggers loopback runners for faster drain. Without Action Scheduler or a caller-supplied executor, `parallel` falls back to synchronous in-process branch execution.

Agents API hooks Action Scheduler's queue-runner and reaper filters (concurrent batches, batch size, time limit, failure period, timeout period) in exactly one place, `WP_Agent_Action_Scheduler_Runner_Policy`. Consumers should not hook those filters directly; instead return a base policy from `agents_api_action_scheduler_runner_policy` (`array{concurrent_batches, batch_size, time_limit, failure_period, timeout_period}`, second argument is the current blog id). The base is resolved per call for the current blog, so `switch_to_blog()` yields that blog's policy; defaults are Action Scheduler's own values, and non-positive or non-numeric values fall back to them. Agents API composes on top: concurrent batches are raised by in-flight branch headroom (capped at `MAX_BRANCH_CONCURRENCY`) plus additive resume/reconcile/aggregate slots, batch size is clamped to 1 while branch or aggregate work is in flight, time limit is the base, and the failure/timeout periods are at least the branch reaper window (`agents_workflow_branch_failure_period`, default 3600 seconds).

The same base policy carries three opt-in boolean runner features, all default `false` and re-evaluated per blog on `action_scheduler_init` by `WP_Agent_Action_Scheduler_Runner_Features`:

- `async_dispatch_outside_admin`: Action Scheduler only dispatches its async queue runner from wp-admin requests, so system-cron sites drain about one batch per tick. When enabled, non-admin requests dispatch the async runner on `shutdown` through Action Scheduler's public `ActionScheduler_AsyncRequest_QueueRunner` API when due pending actions exist and the runner is below its concurrent-batch ceiling, throttled by Action Scheduler's `async-request-runner` lock. While enabled, a callback on `action_scheduler_allow_async_request_runner` also refuses every async dispatch, including Action Scheduler's own chain, when all due pending actions are already claimed by another batch; otherwise runners that can claim nothing would keep dispatching successors.
- `retry_transient_claim_deadlocks`: replaces the default `action_scheduler_run_queue` callback with a named, idempotent wrapper that retries `run()` up to 5 attempts with exponential backoff plus jitter, only for MySQL "Deadlock found when trying to get lock" and "Lock wait timeout exceeded" errors; every other error is rethrown immediately.
- `recover_dead_process_claims`: when a process running a batch is killed (PHP-FPM restart, OOM kill), its claim normally stays stuck, and counts toward the concurrent-batch limit, until the failure and timeout periods expire. When enabled, the next queue run recovers claims whose process is certainly gone, before the concurrent-batch check. See [Recovering claims of dead processes](#recovering-claims-of-dead-processes).

The Action Scheduler executor requires a store that supports concurrent writes for parallel branch execution. MySQL and MariaDB can provide that concurrency. SQLite uses a single database-wide writer lock, so Action Scheduler claims and branch execution serialize even when multiple workers are requested. SQLite remains correct for async branch completion, but it provides no parallel speedup. Consumers that require parallel execution should use MySQL or MariaDB; Agents API does not detect or warn about the active database engine at runtime.

Consumers extend the runner by registering a step type through `register_workflow_step_type()` (see [The step-type registry](#the-step-type-registry)), or, for a one-off handler override on a single runner instance, through the constructor's `$step_handlers` argument. Product-specific steps such as `branch` or nested `workflow` belong in consumers.

Recorder behavior is conservative: `start()` runs before input validation, per-step `update()` calls follow state changes, and recorder-start failure returns a failed run result without executing steps.

### Recovering claims of dead processes

With `recover_dead_process_claims` enabled, `WP_Agent_Action_Scheduler_Claim_Recovery` keeps one small non-autoloaded option row (`agents_as_claim_owner_<claim id>`) per live claim. It names the owner: host name, kernel boot id with PID and time namespaces, process ID, process start time, and a random token for the PHP request. The row is written when the claim is staked and deleted once the claim has no pending or in-progress action left. At the start of each queue run (including `wp action-scheduler run`) recorded owners are examined:

| Owner | Result |
| --- | --- |
| Same host and kernel; the process ID does not exist, or has another start time | Recovered |
| The examining process itself, now serving a different request (a PHP-FPM worker that survived; non-threaded PHP only) | Recovered |
| Process exists with the same start time, however long it has run | Untouched |
| Another host, container or boot; no readable `/proc`; missing or unreadable record; a missing process that cannot be confirmed because the `posix` extension is unavailable | Untouched: the failure and timeout periods apply as before |

Recovery releases the claim's pending actions with `release_claim()`. The interrupted in-progress action gets the outcome Action Scheduler's own cleaner gives it: it is marked failed, `action_scheduler_failed_action` fires (with the seconds since the action started), and it is not run again, nor is the next instance of a recurring action scheduled. Both kinds get an action log entry saying that the process died. Only one runner can recover a claim, and a runner that dies while recovering is itself recovered later.

If an action is run by a process that did not claim it (the admin list's "Run" link, `wp action-scheduler action run`), its claim's record is dropped and the normal periods apply.

Requirements: Linux, Action Scheduler 3.8.3 or later with its table store, and PHP able to read `/proc` (an `open_basedir` that excludes it disables recovery). A machine reboot changes the boot id, so claims interrupted by a reboot wait for the normal periods.

### Awaiting suspended workflow runs

`WP_Agent_Workflow_Run_Awaiter` is the storage-neutral foreground await service for persisted workflow runs. Call `await( string $run_id, WP_Agent_Workflow_Run_Recorder $recorder, array $options = array() )` from a foreground/orchestrator context such as a CLI command, `wp-cron.php` request, or explicit status poll. The recorder is always caller-owned: Agents API does not resolve an ambient workflow recorder and the awaiter does not implement storage. Pass the same recorder implementation that owns the run so the awaiter and drained branch actions can re-read live state.

The await contract is:

- If `find( $run_id )` returns `null` before or after a drain, the call returns `WP_Error` with code `agents_workflow_run_not_found` and does not fabricate a response.
- If the current run is not `suspended`, no Action Scheduler work is claimed. The response still includes a zero-work `drain` shape with `stop_reason: terminal_status`, the current status in `terminal_state`, normalized hooks/group, and the scoped-drain availability flag.
- If the run is `suspended`, the awaiter delegates to `WP_Agent_Workflow_Scoped_Drain::drain_suspended_run()`. That helper drains only the configured hook + group scope until the run leaves `suspended`, the scope empties, a safety budget stops the loop, Action Scheduler is unavailable, or a re-entrant/claimed-action guard refuses the drain.
- After draining, the awaiter reloads the run from the caller recorder and returns the latest persisted status.

The await response uses schema `agents-api/workflow-run-await/v1` and includes:

| Field | Contract |
| --- | --- |
| `schema` | Versioned await response schema. |
| `run_id` | The persisted run id from the reloaded result. |
| `status` | Latest workflow-run status. |
| `terminal` | `true` only for `succeeded`, `failed`, `skipped`, or `cancelled`. |
| `reconnectable` | `false` for terminal runs; `true` for any nonterminal response, including a budget-exhausted or drain-refused suspended run. |
| `result` | Canonical `agents-api/run-result/v1` run-result envelope when `terminal` is true; `null` while nonterminal. Failed terminal results preserve the canonical error payload. |
| `drain` | Scoped-drain stats: `batches`, `actions_processed`, `completions`, `failures`, `remaining_pending`, `total_pending`, `warnings`, `stop_reason`, `terminal_state`, comma-separated `hooks`, `group`, `available`, plus `skipped_by_filter`, `released_unprocessed`, `claimed`, and `largest_claim` (and `remaining_matching` when an action filter is set). |

Supported await/drain options are forwarded to the scoped drain after validation: `hooks` (string list), `group`, `batch_size`, `limit`, `time_limit_ms`, `time_limit`, `stop_before_timeout_ms`, `stop_before_timeout`, and `execution_context`. Omitted or empty hooks fall back to the Action Scheduler branch executor's branch and resume hooks; an omitted group falls back to the workflow Action Scheduler group. Budget stop reasons such as `limit`, `time_limit`, `timeout_margin`, `memory_limit`, `no_progress`, `as_unavailable`, `refused_reentrant`, and `refused_in_claimed_action` are reported in `drain.stop_reason` rather than converted into errors, so callers can return a reconnectable polling response.

`WP_Agent_Workflow_Scoped_Drain::drain()` also accepts three optional scoping options; omitting them keeps the behavior above:

- `action_filter` — `callable( \ActionScheduler_Action $action, int $action_id ): bool`. After each claim only matching actions run; non-matching claimed actions are unclaimed immediately and stay pending for other runners (`skipped_by_filter`). The loop's empty and no-progress checks count only matching due actions.
- `claim_size` — actions claimed per batch (defaults to the per-batch processing budget).
- `look_ahead` — size each claim from the matching due pending count, capped by `claim_size` and the remaining `limit` budget.

Claimed actions left unprocessed by a timeout, memory, or budget stop are released before the batch returns and counted in `released_unprocessed`, so a stopped drain never strands claims.

Do not call the drain from inside one of the scoped branch or resume actions. `WP_Agent_Workflow_Scoped_Drain` checks the live action stack and a process-level guard and refuses those contexts to avoid self-deadlocking a worker that is holding an Action Scheduler claim while trying to claim sibling actions.

### The `await` primitive

`await` is the generic "park a step on an external durable job" wait (agents-api#577). It reuses the same suspend/resume model `parallel` already uses — a step handler returns `_suspend`, the runner persists a table-free frame under `metadata._suspension`, and the run stays `suspended` until something resumes it — but for a SINGLE opaque external wait instead of a dispatched branch set.

A step handler suspends with:

```php
return array(
    '_suspend' => array(
        'kind'       => 'await',
        'wait_id'    => $opaque_external_job_id, // caller-defined, opaque to the substrate
        'timeout_at' => $unix_timestamp,          // optional
    ),
);
```

The runner stamps the frame with `kind`, `wait_id`, `timeout_at` (when given), and a freshly minted `generation` — an unguessable identity for this exact suspension INSTANCE, distinct from the caller-opaque `wait_id`. The owning runtime key (#567) rides the frame exactly like it does for `parallel`.

Something outside the run — a webhook handler, a scheduled poll, another workflow's terminal hook — completes the wait:

```php
$result = AgentsAPI\AI\Workflows\agents_workflow_complete_wait(
    $runtime,   // owning runtime key; '' for legacy/unattributed runs
    $run_id,
    $wait_id,
    array(
        'status' => 'succeeded', // or 'failed'
        'output' => array( /* becomes the step's output */ ),
        'error'  => array( 'code' => '...', 'message' => '...' ), // when status is 'failed'
    )
);
```

or through the ability `agents/complete-workflow-wait` (`show_in_rest` false by default; permission `current_user_can( 'manage_options' )`, filterable with `agents_workflow_complete_wait_permission`, mirroring the other workflow control abilities).

Contract:

- **Exactly once.** The completion is delivered under the same per-run reconcile lock `parallel` reconcile uses. The FIRST caller to observe the wait still open atomically claims it and splices the output/error into the suspended step's record; a second caller — a duplicate delivery, or a real completion racing its own timeout — sees the claim already consumed and returns the current run state untouched, before resume ever runs.
- **Bindings.** After a successful completion, downstream steps see the output through the normal `${steps.<id>.output}` bindings, exactly like any other step.
- **Wrong or unknown `wait_id`.** A completion whose `wait_id` does not match the run's currently suspended wait (or whose run is not suspended on `await` at all) returns `WP_Error`, not a silent no-op.
- **`failed` completions.** Mark the waited step failed and follow the runner's normal failure semantics — the run terminalizes failed unless `continue_on_error` keeps it going, exactly like a synchronous step failure.
- **Timeout.** When the directive names a `timeout_at` and Action Scheduler is present (`as_schedule_single_action()`), one action is scheduled under the `agents_workflow_await_timeout` hook, group `agents-api-run-{md5(run_id)}`, carrying `{ run_id, wait_id, generation, runtime }`. It fires the wait as `failed` with error code `workflow_wait_timeout` through the SAME exactly-once path, fenced to the exact suspension `generation` so a stale timeout (the run resumed and suspended again on the same `wait_id`) cannot touch a newer, unrelated suspension. No Action Scheduler present → no timeout is scheduled; the wait can still be completed manually or never times out.
- **Cancellation.** No `await`-specific cancellation code exists. A cancelled run suspended on `await` uses the runner's existing fence unmodified: the intent stages via `WP_Agent_Run_Control::request_cancel()`/`stage_cancellation()`, and the next thing that advances the run — a real completion, or the timeout — resumes through `WP_Agent_Workflow_Runner::resume()`, whose step loop checks `is_cancel_requested()` before running the next step and terminalizes `cancelled` (discarding the spliced output) instead of the completion's own outcome. A later completion after that is a no-op like any other post-terminal completion.

## Workflow abilities and permissions

`src/Workflows/register-agents-workflow-abilities.php` registers three abilities:

| Ability | Purpose | Default permission |
| --- | --- | --- |
| `agents/run-workflow` | Dispatch a registered or inline workflow to a consumer runtime. | `current_user_can( 'manage_options' )`, filterable with `agents_run_workflow_permission`. |
| `agents/validate-workflow` | Structurally validate a supplied workflow spec. | `is_user_logged_in()`, filterable with `agents_validate_workflow_permission`. |
| `agents/describe-workflow` | Return an in-memory registered workflow spec and inputs. | Same permission callback as run workflow. |

`agents/run-workflow` routes to the runtime that owns the target workflow (#567). When the owning runtime key is identifiable — an explicit `runtime` input, or the registered spec's `meta['runtime']` — the dispatcher looks it up in the runtime-scoped handler map registered on the `wp_agent_workflow_runtime_handlers` filter and calls only that entry; a matching runtime with no registered handler is a `no_handler` error, with no fallback to any other registered handler. `register_workflow_runtime_handler( string $runtime, callable $handler, int $priority = 10 )` is the convenience helper. When no runtime is identifiable (no explicit `runtime` input and no registered spec `meta['runtime']`), the unattributed-dispatch rule applies: exactly one registered handler dispatches to it; zero registered handlers is `no_handler`; more than one registered handler is `agents_run_workflow_ambiguous_runtime`, listing the registered keys, since the dispatcher can't guess which runtime should own the run. If no handler is present or a handler returns the wrong type, the dispatcher returns `WP_Error` and fires `agents_run_workflow_dispatch_failed` for observability.

Workflow runs carry an owning runtime key end to end: the runner's `runtime` option is stamped onto the run (`metadata._runtime`) and the execution context, and every Action Scheduler continuation payload (branch, aggregate, reconcile retry, resume) carries it alongside `run_id`. Recorder resolution via the `wp_agent_workflow_run_recorder` filter receives `( $recorder, $runtime, $run_id )`: a consumer returns its recorder only for runs whose `$runtime` it owns and `null` otherwise, so multiple consumers on one site can each reconcile their own suspended runs. Runs started before runtime attribution existed resolve with `$runtime === ''`.

## Routines and scheduling

`AgentsAPI\AI\Routines\WP_Agent_Routine` models a persistent scheduled invocation. A routine differs from a workflow because a `chat`-targeted routine reuses the same conversation session across every wake, letting context accumulate.

Required shape:

- routine id slug;
- exactly one wake target: an `agent` slug or an `ability` slug (see [Wake targets](#wake-targets));
- exactly one trigger: positive `interval` seconds or non-empty cron `expression`.

Optional fields include `label`, `prompt`, `session_id`, and `meta` (for `chat` targets), `input` (for `ability` targets), and `timezone` (for `expression` triggers, see [Routine timezone](#routine-timezone)). When `session_id` is omitted, the default is `routine:<id>`.

Action Scheduler bridges and listeners are optional operational adapters. The substrate detects Action Scheduler at runtime and no-ops cleanly when absent; `composer.json` suggests `woocommerce/action-scheduler` for scheduled workflow/routine execution.

### Wake targets

A routine's wake target is what the scheduled listener dispatches when the schedule fires. `WP_Agent_Routine::get_target_type()` reports `WP_Agent_Routine::TARGET_CHAT` (the default) or `WP_Agent_Routine::TARGET_ABILITY`:

- **`agent`** (chat target) — sends the routine's `prompt` to the named agent through the canonical `agents/chat` ability, reusing the routine's persistent `session_id`. This is today's behavior, unchanged.
- **`ability`** (ability target) — executes the named ability directly, passing the routine's `input` array. No agent, prompt, or session is involved; `get_agent_slug()` returns an empty string and `session_id`/`prompt` stay unused.

Exactly one of `agent` / `ability` is required — providing both or neither throws. `WP_Agent_Routine::to_array()` always includes a `target` key and adds `ability` + `input` for ability targets, so operators can see what a routine does.

Permission differs by target. The scheduled invocation runs as the cron/loopback principal: the chat path lifts the `agents/chat` permission gate for that one invocation (existing behavior), while the ability path **denies by default** — there is no implicit elevation and no per-ability bypass. The listener fires `apply_filters( 'wp_agent_routine_ability_permission', false, $routine, $ability )` and only executes when a consumer's filter returns true. Consumers that register ability-targeted routines opt in by filtering, typically scoped to the abilities they own.

Failure reporting is uniform: a missing ability (`ability_missing`), a denied permission filter (`permission_denied`), or a `WP_Error` returned by the ability (its error code) all fire `agents_run_routine_dispatch_failed`. Successful ability results arrive through the same `wp_agent_routine_run_completed` action as chat results, with the ability output as the second argument.

### Routine backends

Durable scheduling sits behind a contract: `WP_Agent_Routine_Backend` (in `src/Routines/`) is the only scheduling surface the registry consumes — availability, register/repair/unregister, pause/resume, run-now, pause-state and generation reads, `pending_by_routine()` / `cancel()` for reconcile (handles are opaque ints), and `next_runs( $routine_ids )` for status surfaces (routine id => next pending wake timestamp or `null`; a read that never repairs). `register()` is the cheap declaration entry point; `repair()` is the authoritative check-and-repair that never trusts recorded state. The registry resolves one backend per request through the `wp_agent_routine_backend` filter; the default is the Action Scheduler bridge (`WP_Agent_Routine_Action_Scheduler_Bridge`) when Action Scheduler is present, and `null` otherwise. With no backend, routines are still registered and their lifecycle hooks still fire, but nothing is scheduled and `reconcile()` reports a `_scheduler` error. Consumers replace the backend by filtering in their own `WP_Agent_Routine_Backend` implementation.

`register()` is idempotent **and cheap to call on every boot, even for hundreds of persisted routines — and the cheap path touches Action Scheduler not at all**. The bridge keeps one persisted record of what it last scheduled: a single non-autoloaded option (`agents_routine_schedules`) mapping routine id → `['signature' => string, 'action_id' => int]`, where the signature is exactly what the matcher compares — trigger type plus interval seconds, or cron expression and timezone. When a declaration's signature matches its record, `register()` returns before issuing a single `as_get_scheduled_actions()` query or `fetch_action()` call; reading the record costs one `get_option()` per request, independent of routine count. Only a missing or changed signature reaches the store, serialized through a short single-flight per-routine lock (`agents_routine_schedule_lock_<id>`, the same shared atomic `$wpdb` compare-and-set as the reconcile lock — see the shared lock helper below — with a 30-second stale takeover) so two concurrent processes can never both check-then-schedule — the race that used to mint duplicate chains; a losing caller no-ops. A consumer that must re-declare all of its routines on every request (the in-memory registry does not persist across requests) no longer pays any per-routine scheduler I/O once every record matches.

Whenever a `register()` or reconcile call does reach Action Scheduler, it enforces **one chain per routine**: among the routine's pending actions that carry its schedule, exactly the lowest-id chain that is live (at or above the routine's current watermark) is kept and every other pending scheduled action for that routine is cancelled by id — healing duplicate chains left by earlier versions or crashed requests. An action already claimed by an in-flight worker is not part of the pending set (Action Scheduler marks claimed actions in-progress), so a collapse never breaks a running worker. When no live matching chain exists (missing schedule, changed interval/expression, or a chain that is entirely below the current watermark), a fresh chain is scheduled, the generation/watermark fence is advanced, and the record is rewritten.

The trade-off is deliberate: plain declarations trust the record, so an out-of-band deletion (pruned store, restored backup, manually deleted row) is invisible to them. A lost chain is restored within one hour by the WP-Cron routine repair (below), and on demand by `WP_Agent_Routine_Registry::reconcile()` — via the backend contract's `repair( $routine )` method, which never trusts recorded state.

### Routine generation + watermark fencing

Every `WP_Agent_Routine_Action_Scheduler_Bridge` register call that actually schedules something (i.e. skips the no-op path above) mints a fresh generation (`wp_generate_uuid4()`) and records it, alongside the new chain's first action id as a **watermark**, in ONE non-autoloaded option per routine: `agents_routine_generation_<routine_id>` holds `[ 'generation' => string, 'watermark' => int ]`. Scheduled action args stay purely logical — `array( 'routine_id' => ... )` — so Action Scheduler's exact-match queries keep working.

Fencing needs **no per-action bookkeeping at all**. Action Scheduler action ids are a global, strictly increasing sequence: every action in a chain (the initial insert and every recurrence successor AS spawns) has an id at or above the chain's own watermark, and every action from a superseded chain — including one already claimed by an in-flight worker when the supersede happened — has an id below it. `action_scheduler_before_execute` fires before the queue runner re-checks that the action is still pending; when the fetched action's id is below its routine's current watermark, the bridge cancels it there (firing `agents_routine_action_fenced( $routine_id, $generation, $action_id )` for observability) and the runner's own status check then ignores it, so no recurrence successor is spawned. A routine with no recorded watermark yet (never re-registered this process, or a pre-fix legacy action) is never fenced.

Earlier versions stamped a generation onto every stored action individually, in a per-action option (`agents_routine_action_generation_<action_id>`) written on the `action_scheduler_stored_action` hook. That hook no longer exists: the option was only ever deleted by `cancel()`, and `register()`'s prior unconditional unschedule-and-reschedule never routed through `cancel()`, so the option accumulated without bound — one production site reached 302,623 orphaned rows (10 MB of `wp_options`) against 596 live pending actions. `WP_Agent_Routine_Action_Scheduler_Bridge::purge_legacy_action_generation_options()` is a one-shot cleanup (single `DELETE ... LIKE` query) for rows a pre-fix version already left behind; it runs at most once per site, gated by a persisted marker option checked on `init` rather than a plugin-activation hook (agents-api ships far more often as a Composer-embedded library inside a consumer plugin than as its own activatable plugin).

`WP_Agent_Routine_Registry::current_generation( $id )` exposes the persisted routine generation; `unregister()` deletes the whole per-routine option (generation and watermark together).

### Routine stagger

Routines registered with the same interval would all fire in the same second. `WP_Agent_Routine` accepts `stagger => bool|int` (default `true` for interval routines, `false` for cron expressions, where the expression already *is* the slot; an int is an explicit max window in seconds). `WP_Agent_Routine::stagger_offset()` computes `crc32( 'agents_routine_stagger_' . $id ) % min( interval, max_window )`, capped by `WP_Agent_Routine::MAX_STAGGER_SECONDS` (one hour). The bridge adds the offset to the first-run timestamp. The offset depends only on the routine id, so re-registration always lands the routine back in the same slot — and, since the offset only affects the first-run timestamp and never the recurrence itself, it never causes an unchanged re-register to be mistaken for a schedule mismatch.

### Routine timezone

A cron `expression` is read in the routine's `timezone`, which defaults to the site's timezone setting: `0 9 * * 1` means Monday at 9:00 on the site's clock, all year. `timezone` accepts what `wp_timezone_string()` returns, a name such as `America/New_York` or an offset such as `+05:30`. When the site's timezone changes, routines that don't name their own are rescheduled at their next declaration.

Action Scheduler always reads its own cron actions in UTC, so the bridge doesn't use them. It schedules a single action for the next occurrence, and schedules the following one when that run ends, whether it succeeded or failed. Action Scheduler counts a run as failed after five minutes by default, even when it is still going, so a longer run can overlap the next one, as with interval routines. Occurrences missed while a run was in progress or the queue was stopped are skipped, not queued up. If the process dies during a run without Action Scheduler noticing, nothing is pending until the hourly repair schedules the next occurrence.

When the clocks change, an expression with set hours runs once per matching date: a time in the skipped hour runs an hour later on the clock, and a time in the repeated hour runs only the first time. An expression with `*` in its hour field keeps running through the change.

Before `timezone` existed, expressions were read in UTC. A routine that needs that passes `timezone => 'UTC'`.

### Routine first run

An interval routine can anchor its first run to a wall-clock time with `first_run => <Unix timestamp>` (for example "weekly, first run next Thursday 15:00 UTC"). When a backend starts a new chain and `first_run` is in the future, the chain starts there instead of at `now + stagger_offset()`; `stagger_offset()` is `0` for an anchored routine. `first_run` is not schedule-significant: re-registering with a different value keeps the live chain, so a consumer may recompute a relative anchor on every boot without churn. Cron-expression routines reject `first_run`, because the expression already defines the slots.

### Hourly WP-Cron routine repair

Agents API declares ONE WordPress cron event on `init`: hook `wp_agent_routines_reconcile`, recurrence `hourly` (in `src/Routines/register-routine-bridge-sync.php`, alongside the declaration listeners). The declaration is guarded by `wp_next_scheduled()`, so any number of `init` fires schedule exactly one event, and the guard itself reads the autoloaded `cron` option — it costs no queries per request. Firing the event runs `WP_Agent_Routine_Registry::reconcile()` in apply mode (the lock-protected path) and fires `wp_agent_routines_reconcile_completed` with the reconcile report (`enqueued`/`removed`/`unchanged`/`errors`) so consumers can log or alert on it.

This is the scheduled counterpart to the record fast path above: since declarations trust the persisted schedule record, a chain lost out of band (cancelled in the Action Scheduler admin UI, a pruned or restored table) stays lost until something authoritative runs. The repair lives in WP-Cron rather than Action Scheduler on purpose — losing Action Scheduler chains cannot also take out the mechanism that restores them — and it runs through `$wpdb`, not the options API, so a stale or cached-away lock row can never wedge it. There is deliberately no unschedule-on-deactivation hook and no self-repair machinery for the event itself: agents-api ships far more often as a Composer-embedded library inside a consumer plugin than as its own activatable plugin, so there is no deactivation path that would fire for most real installs, and a leftover event after removal is inert.

### Routine reconcile

`WP_Agent_Routine_Registry::reconcile( array $opts = [] )` repairs drift between the registry and the Action Scheduler store. For every registered, non-paused routine it calls the backend's authoritative `repair()`: pending-action coverage is verified against the real store by logical identity (never against the schedule record), duplicate matching chains are collapsed to one live chain, a missing or entirely-stale schedule is re-enqueued, and the schedule record is (re)written so later declarations fast-path again; pending routine actions whose logical `routine_id` is not registered (or is durably paused) are unscheduled as orphans. It returns `array( 'enqueued' => [ids], 'removed' => [ids], 'unchanged' => [ids], 'errors' => [id => message] )`; `$opts['dry_run']` reports the same shape without writing. `pending_by_routine()` (the one bulk read reconcile uses) always forces a fresh fetch of the Action Scheduler store — reconcile's entire purpose is authoritative drift detection, so trusting recorded state would defeat the point; that fresh read also refreshes the request-scoped map `repair()` walks, so a reconcile run pays exactly one bulk read.

The run is serialized through a `$wpdb`-level compare-and-set lock (`agents_routine_reconcile_lock`; a single `INSERT ... ON DUPLICATE KEY UPDATE` against `wp_options`) that never trusts `get_option()`/the options cache for the decision — only the real DB row. A lock older than five minutes is treated as stale and taken over atomically in the same query, and the lock is always released (a direct `DELETE`, again bypassing the cache) in a `finally`. This closes a production failure mode where a killed request left the lock option cached (e.g. in Redis) with no backing DB row: `add_option()` always failed because the cache said the option existed, the stale check read that same cached value, and `delete_option()` found nothing in the DB to delete — the lock stayed stuck "held" until the cache entry was manually cleared. Reading and writing exclusively through `$wpdb`, with an explicit `wp_cache_delete()` after every write, means a stale cache entry with no backing row can never block acquisition.

Both routine locks — this one and the bridge's per-routine schedule lock — share one internal helper, `AgentsAPI\AI\Routines\WP_Agent_Routine_Option_Lock` (`acquire( $option_name, $ttl )` / `release( $option_name )`): one atomic query decides insert, stale takeover, or "someone fresh holds it", so two processes that both observe the same stale lock cannot both take it over — only the first write changes the row and the second reports zero affected rows.

Pause state is durable: the bridge maintains the `agents_routine_paused` option so reconcile can distinguish "unscheduled on purpose" from "missing by drift" across requests, even though the registry itself stays in-memory. Registering a paused routine again (as hosts do on every request) puts it in the registry but keeps it paused and unscheduled: `register()` returns `false` without firing `wp_agent_routine_schedule_requested`. Only `resume()` and `unregister()` clear the pause. `unregister()` and `pause()` also drop the routine's entry from the `agents_routine_schedules` record, so a later `register()`/`resume()` cannot fast-path on a signature whose action no longer exists.

The `agents/reconcile-routines` ability (`show_in_rest: true`, annotations `destructive: true, idempotent: true`) exposes the same operation to ability consumers: input `{ dry_run?: bool }`, output the reconcile report, permission `current_user_can( 'manage_options' )` filterable via `agents_reconcile_routines_permission`.

## Transcripts and approvals

Transcript contracts live in `src/Transcripts/` and runtime persister contracts live in `src/Runtime/`:

- `WP_Agent_Conversation_Store`: session and transcript persistence surface, including workspace-stamped sessions and provider continuity metadata.
- `WP_Agent_Conversation_Lock` and `WP_Agent_Null_Conversation_Lock`: lock contracts used by the conversation loop to avoid concurrent session mutation.
- `WP_Agent_Transcript_Persister` and `WP_Agent_Null_Transcript_Persister`: loop-level persistence adapters.

### Canonical conversation sessions

Agents API owns the canonical conversation-session ability surface for agent chat connectors:

| Ability | Purpose |
| --- | --- |
| `agents/list-tasks` | List readable conversations for an agent in the A2A `ListTasks` format (legacy 0.3 task shape), including channel metadata. With `protocolVersion` `1.0`, list the caller's own turns as 1.0 tasks. |
| `agents/get-task` | Read one of the caller's turns as an A2A 1.0 `Task`. |
| `agents/cancel-task` | Request cancellation of one of the caller's turns. |
| `agents/list-conversation-sessions` | List sessions for the resolved `(workspace, owner)` tuple, or use `added_only: true` to find sessions shared directly with the caller outside channels they can already read. |
| `agents/search-conversation-sessions` | Search messages and session titles across readable conversations in the requested workspace. |
| `agents/get-conversation-session` | Read one session owned by the current principal. |
| `agents/create-conversation-session` | Create an empty session for the current principal. |
| `agents/update-conversation-session-title` | Update the stored display title. People can rename a thread in a native channel if they can post in it, including through site-team access or thread membership. External channels still require participation, and people cannot rename direct conversations. Agent-token permissions are unchanged. |
| `agents/delete-conversation-session` | Idempotently delete the session. |
| `agents/upload-file` | Save a file to the Media Library as the signed-in user with `upload_files` and return attachment metadata and a URL accessible to anyone who has it. See [External Clients](external-clients.md#upload-a-conversation-file). |

The backing store is resolved through `WP_Agent_Conversation_Sessions::get_store()`, which accepts a direct `conversation_store` context value or the `wp_agent_conversation_store` filter. This keeps the contract storage-neutral: runtimes can use posts, custom tables, remote stores, files, or in-memory fakes as long as they implement the interface.

Canonical session rows should expose stable generic fields when available: `session_id`, `workspace_type`, `workspace_id`, `owner_type`, `owner_key`, `user_id`, `agent_slug`, `title`, `messages`, `metadata`, `provider`, `model`, `provider_response_id`, `context`, `created_at`, `updated_at`, `last_read_at`, and `expires_at`. `list_sessions()` always omits `messages`. Create and list accept an opaque `scope` and an optional `parent_session_id`; both filters apply within the resolved owner and workspace. Use `read_messages()` to fetch bounded pages using `next_cursor` and `append_messages()` to append new items. Stores preserve supplied item IDs; the table store assigns IDs to unkeyed message envelopes. `get_session()` still reads the complete transcript by default. `update_session()` accepts the complete transcript and metadata for conversation-loop callers; the table store appends only the tail when a growing transcript matches the stored boundary. The provider fields link the transcript to provider-side continuation state without making the session store own run-status storage.

These abilities resolve the caller from server-side state only: the `agents_api_execution_principal` resolver chain and the current WordPress user. A `principal` key in ability input is ignored unless it is an in-process `WP_Agent_Execution_Principal` instance passed by PHP to the execute callbacks; serialized (array) principals never establish identity. Run-control abilities (`WP_Agent_Chat_Run_Control::context_from_input()`) follow the same rule, and tool calls never forward a model-supplied `principal` argument.

Principal-aware stores should implement `WP_Agent_Principal_Conversation_Store` for non-user owners such as browser sessions, external conversation identities, tokens, or system principals. Stores that hash or hide owner keys should also implement `WP_Agent_Principal_Conversation_Session_Reader` so `get`, `update-title`, and `delete` can verify ownership without exposing raw owner keys in generic rows.

Search is optional: user-owned stores can implement `WP_Agent_Searchable_Conversation_Store`; stores and wrappers that preserve opaque owner keys can implement `WP_Agent_Principal_Searchable_Conversation_Store`. The built-in table store supports both. It searches migrated message rows using MySQL/MariaDB natural-language FULLTEXT when available and literal substring matching otherwise. Title matches return hits for messages in the matching session, with the title as the snippet if the message content did not match. A session without message rows cannot produce hits.

With the table store, omit `session_owner` to search your user-owned history and every channel you can read: channels you posted in through native or linked connector identities, channels where you're a `user:` member (directly or through a parent channel), and native channels with `site` visibility. An agent token instead searches sessions it participated in, either as the starting agent or through an attributed message. Pass `session_owner` to keep the single-owner search; for an agent token explicitly searching a channel, that still means sessions it started. Custom stores keep their single-owner search behavior.

Pass `query` and, optionally, `agent` (the starting agent), `context`, inclusive message timestamps `since`/`until` (GMT, `Y-m-d H:i:s`), `limit` (default 20, max 100), and `offset`. The table store also accepts `connector` (use `""` for native channels) and `channel_id` (an integer channel ID); either filter restricts hits to matching readable channels. Each hit includes `session_id`, `title`, `item_id`, `snippet`, `created_gmt`, and a one-based `sequence`; subtract one from `sequence` to read starting at the matching message. Channel hits include `channel` in the same shape as `ListTasks`'s `metadata.channel`, including the immediate parent when available.

Runtimes can expose `agents/search-conversation-sessions` as a read-only ability tool. The ability tool executor uses the host-provided execution principal for the search, not a model-supplied identity. From WP-CLI, `wp agents sessions search 'release planning' --user=alice` still searches the selected user's own history on the current site.

Product-specific state belongs in `metadata` under namespaced keys. For example, a consumer plugin can keep read/progress/reporting fields under `metadata['example_vendor']` while exposing the canonical Agents API fields to connector clients. Consumer-specific abilities, REST routes, and CLI commands can then become compatibility/product aliases over its adapter instead of a parallel generic contract.

Writers can register exact top-level string keys with `agents_conversation_session_private_metadata_keys` (empty by default) to omit them from session metadata in ability responses. Writers can still read those keys directly from the store.

### Recording conversation channels

A recording bridge authenticates with the token of the registered agent whose conversations it records. If the host supplies a numeric effective agent ID, map it to the registered slug with `agents_api_principal_agent_slug` (the second argument is the authenticated execution principal). A WordPress user session, including an administrator's, cannot record a channel or move a session into one.

Use `agents/record-channel` to upsert shared channel structure, then create a session with `session_owner: { "type": "channel", "key": "<channel id>" }`. The session's `agent` defaults to the authenticated slug and cannot be set to another agent. An agent can record messages in its own channel sessions. It can also read a session by ID after an authorized chat turn has added a message attributed to that agent. Channel discovery still lists channels with sessions started by that agent. Recorder author fields are trusted only when the agent token matches the session's `agent_slug`. People still read and append through linked channel participation, with no administrator bypass.

Use `agents/move-conversation-session` to move an existing session for the authenticated agent into any recorded channel in the site's channel store. The session must match the requested workspace and the agent's slug, regardless of its current owner.

### Legacy table transcript migration

The table store serves legacy longtext transcripts read-only during rollout, including
paged reads with stable IDs. A transcript write converts only its own session, atomically
with the caller's update or append. The version-gated schema upgrade does not drain
legacy transcripts.

By default Agents API schedules a leased WP-Cron drain. Hosts that run their own
migrations should return their identifier from `agents_api_conversation_store_migration_owner`
before `init`. Any value other than `'agents-api'` disables scheduling and execution of
the Agents API drain, including previously queued events.

For each site using the table backend, inspect `legacy_transcript_status()` for `remaining`
and `legacy_column`. In the host's background runner, call `migrate_legacy_transcripts( $limit )`
and check for `WP_Error` before using `migrated`, `remaining`, and `complete`. Each call
moves at most `$limit` sessions (up to 100); retry until `complete` is true. A backlog of
zero is not yet complete if `legacy_column` is still true: the runner must retire the
column. Operators can also repeat `wp agents sessions migrate-messages` to run the same
API manually. This is separate from the existing posts-to-table migration described in
[Default Stores Companion](default-stores-companion.md#table-backend-614).

### Approval primitives

Approval primitives live in `src/Approvals/`:

- `WP_Agent_Pending_Action`: JSON-friendly proposal and audit value object.
- `WP_Agent_Pending_Action_Status`: pending/applying/accepted/rejected/expired/deleted/failed vocabulary.
- `WP_Agent_Approval_Decision`: resolver decision value object.
- `WP_Agent_Pending_Action_Store`: durable queue/audit interface.
- `WP_Agent_Pending_Action_Observer`: lifecycle observer contract for stores that emit stored/resolved/expired events.
- `WP_Agent_Pending_Action_Resolver`: accept/reject resolution contract.
- `WP_Agent_Resolution_Actor`: immutable, principal-derived resolution provenance.
- `WP_Agent_Pending_Action_Handler`: product handler contract for permission checks and applying/rejecting proposals.
- `WP_Agent_Table_Pending_Action_Store`: built-in store, one table per site.
- `WP_Agent_Default_Pending_Action_Resolver`: built-in resolver for that store.
- `WP_Agent_Pending_Action_Receipt`: one-time proof that an operation was approved.

Store implementations own observer registration and invocation. Observers should tolerate duplicate lifecycle calls and avoid throwing; stores should defensively catch observer failures so notification, logging, or metrics observers cannot break durable approval state transitions.

Consumers own admin/chat UI, REST routes, queues, product-specific apply/reject handlers, event adapters, and authorization ceilings for transcript and approval materialization.

### Built-in approval store

With no host store registered, actions are kept in `{$wpdb->prefix}agents_api_pending_actions`. The table is created by the first write; until then reads are empty. The store and its resolver run last on `wp_agent_pending_action_store` and `wp_agent_pending_action_resolver`, so a host's own always win. A host that registers its own store must also register a resolver for it. To turn the built-in ones off:

```php
add_filter(
	'agents_api_enable_default_store',
	static fn( $enabled, $name ) => 'approvals' === $name ? false : $enabled,
	10,
	2
);
```

**Applying.** Accepting a call held by the [approval gate](runtime-and-tools.md#ability-lifecycle-bridge) runs that ability with the action's `apply_input`, without asking for approval again. It runs as the person accepting, and the ability's own permission check applies. Without a handler, `apply_input` must therefore be valid input for the ability. For other kinds, register a handler. A handler for a held call's kind replaces running the ability:

```php
add_filter(
	'wp_agent_pending_action_handlers',
	static fn( array $handlers ) => $handlers + array( 'example/refund' => new Example_Refund_Handler() )
);
```

An action whose kind has no handler returns `agents_pending_action_no_handler` and stays pending.

**Who may decide.** The signed-in person the action was raised for, and people with `manage_options`. The person is the action's `creator` when that is `user:<id>`, otherwise the user the agent was acting for when it was saved. Agent tokens, runtimes and other automation can't decide unless a host allows them (below). A handler's `can_resolve_pending_action()` can refuse further. `agents/list-pending-actions` and `agents/get-pending-action` return only actions the person raised, may decide or can read in a conversation (below), without `resolution_metadata`. `agents/summary-pending-actions` counts every action for people with `manage_options`, and their own, or those of a conversation they may read, for everyone else. With this store the abilities are open to every signed-in person by default; `agents_pending_action_permission` still filters that.

**In a conversation.** An action keeps the `session_id` of the conversation it was raised in, or null. A call held during a conversation loop gets it from the loop. A host whose runtime calls abilities outside the loop returns a session it has verified from the `agents_api_current_session_id` filter, or sets `session_id` on the action. To show requests where people are talking, list them with the `session_id` filter: anyone who may read that conversation gets all of its actions, in every status, including `apply_input`. Reading a conversation doesn't allow deciding. Each action returned by `agents/list-pending-actions` and `agents/get-pending-action` has `allowed_decisions`: `accepted`, `rejected`, both or none, for the person asking. Offer only those.

When a person decides, the conversation gets a message from them saying what was approved or declined, and why an approved action failed. Its metadata has `pending_action_id`. It starts no turn; the agent reads it on its next one. If an agent is answering at that moment, the message is saved once it is done.

To allow another authenticated actor, such as an agent, a system task or a person who followed a signed link, or to refuse someone, use `agents_pending_action_can_resolve`:

```php
add_filter(
	'agents_pending_action_can_resolve',
	static fn( $allowed, $action, $decision, $actor, $payload, $context ) =>
		'example/duplicate' === $action->get_kind() && 'system' === $actor->actor_type && 'review' === $actor->actor_key ? true : $allowed,
	10,
	6
);
```

- `$allowed` starts as the rule above, and only `true` allows. `$payload` and `$context` come from the caller, so check any proof in them.
- Someone who isn't allowed gets `agents_pending_action_not_found`. The filter changes who may decide, not who may list or read actions.
- An actor that isn't a signed-in person can be allowed only for a kind that has a handler. A held call without one runs only as the signed-in person accepting it, whatever the filter returns.
- `resolver` is `user:<id>` for a signed-in person and `<actor_type>:<actor_key>` otherwise. An actor with neither is always refused.
- An agent can't decide an action it staged, and [model-driven decisions](#pending-action-resolution) stay refused. This filter can't change either.
- The host supplies the actor's principal through `agents_api_execution_principal`. If the current user isn't a signed-in person who may use the abilities, allow the call through `agents_pending_action_permission` too.

**Who it's for.** An action is raised for the signed-in person the agent is answering, or the one named as its `creator`. A host whose agent runs as one account whoever is asking names the person with `agents_pending_action_person`, which gets their user ID and the action. Return only a person the host itself knows asked. They see the action and may decide it with their own permissions.

**Approving without asking.** `agents/set-approval-mode` saves `ask` or `approve` on the current site. Use `mode: default` to remove just the selected setting. In the default `scope: person`, a signed-in person can choose for one agent or omit `agent` to choose for all agents. In `scope: agent`, both abilities require a registered agent and the same permission as `agents/grant-agent-access`. A manager can name an existing user ID in `person` or omit it to set a rule for everyone. In either scope, omit `tool` to set the mode for everything. Agents can't call either ability.

For each personal choice, a setting for the named agent takes precedence over one for all agents with the same tool scope. A matching personal `ask` wins before any manager rule is considered. Otherwise, the first match wins:

1. A rule for this person and tool, including their own `approve` for this tool. A manager's `ask` wins at the same level.
2. A rule for this tool for everyone.
3. A rule for this person for everything, including their own `approve` for everything. A manager's `ask` wins at the same level.
4. A rule for everyone and everything.
5. `ask` if nothing matches.

`agents/get-approval-mode` in person scope accepts an optional `tool` and returns the effective `mode` and its `source` (`person`, `agent`, or `default`). In agent scope it returns the mode for everyone and everything (or `ask` if unset) and a `rules` list. Each rule has a `mode` and may name a `person` and a `tool`. Older agent defaults still apply to everyone and everything. An agent can have up to 500 rules. Deleting a user's account removes their rules; deleting an agent clears its rules and personal choices for that agent.

The tool name comes from the stored action, never from later model input. It is the host's `metadata['tool']` if set, otherwise the ability name for a held call, otherwise the action's kind.

With `approve`, an action raised for that person is still saved, then accepted as them through the resolver above, so permissions, handlers and the audit trail work the same. The agent gets the result instead of an `approval_required` envelope, and lists show `automatic: true`. No message is added to the conversation. If they may not approve it, it waits as usual. So does an action raised when someone else is speaking to an agent that acts for them, such as through a connector.

A product can use its own rule instead, such as a setting per conversation or per kind of action:

```php
add_filter(
	'agents_api_approval_mode',
	static fn( $mode, $action, $user_id ) => example_chat_approves( $action->get_session_id(), $user_id ) ? 'approve' : $mode,
	10,
	3
);
```

An action raised with `always_ask` set to `true` in its `metadata` waits for a person whatever the mode. Use it for what should never happen unseen, such as spending money. `agents_api_pending_action_always_ask` changes that per action.

This applies to calls held by the approval gate, and to abilities an agent calls that save an action themselves and return its `approval_required` envelope. A runtime that runs tools without `WP_Agent_Ability_Dispatcher::dispatch_for_model()` passes each result through `agents_maybe_approve_result( $result, $principal )`. The principal says who the agent is answering, so a guest's request isn't approved as the person the agent acts for.

**Outcomes.** One decision wins: the action moves from `pending` to `applying` in a single update before anything runs, then to `accepted`. If applying it returns a `WP_Error`, returns `success => false` or throws, it ends as `failed` with the error in `resolution_error`, and the caller gets `agents_pending_action_apply_failed`. An action that has been `applying` for a day is also marked `failed`, because its outcome is unknown. That is final, even if the apply reports back later. A failed action isn't retried; raise a new one. An action past `expires_at` becomes `expired` and can't be decided. Rejecting applies nothing; a handler is told about it afterwards.

Handlers get the approval as `$context['receipt']`. `consume( $operation, $input )` returns true once, for the exact kind (or ability name, for a held call) and `apply_input` that was approved. An action ID can be stored only once.

**Announcements.** The built-in store fires a WordPress action once for each change it saved:

| Action | Arguments | When |
|---|---|---|
| `wp_agent_pending_action_stored` | `$action` | A new action was saved |
| `wp_agent_pending_action_resolved` | `$action`, `$decision`, `$resolver` | The final outcome was saved. `$action` has the status (`accepted`, `rejected` or `failed`), result and error |
| `wp_agent_pending_action_expired` | `$action` | An action expired undecided |

A callback that throws doesn't undo the change, affect other actions or change what the caller gets; its exception is discarded. Expiry is noticed the next time the store is read, or when `expire()` is called, so that is when it is announced. Withdrawing an action with `delete()` isn't announced. The store doesn't call `WP_Agent_Pending_Action_Observer` objects; call yours from these actions. It doesn't delete old rows.

**Importing.** `WP_Agent_Table_Pending_Action_Store::import( $action )` brings in an existing `WP_Agent_Pending_Action` in any status, with its ID, dates, creator, resolver, result, error and metadata. It returns `true` when imported, `false` when the ID is already present (the saved action is left untouched), and a `WP_Error` when it could not be saved, so a batch can run again. Importing announces nothing. An action imported as `pending` is decided like any other: its kind needs a handler, and without a `user:<id>` creator only people with `manage_options` may decide it by default. Lists show the last saved action first, so import the oldest first.

### Pending-action resolution

`agents/resolve-pending-action` takes `action_id`, `decision` (`accepted` or `rejected`), and optional `payload` and `context` objects. There is no `resolver` input. The substrate first resolves the authenticated `WP_Agent_Execution_Principal` through `agents_api_execution_principal`, passing server-derived request context only. When the host does not supply a principal, WordPress application-password or validated cookie authentication can supply one; a current user ID alone is not enough. If neither source supplies a principal, resolution fails without invoking the resolver. Token and runtime integrations must supply their authenticated principal through the hook. Hosts can continue registering their own auth sources with `wp_agent_known_auth_sources`.

Resolution is refused for model-driven dispatch: abilities run by `WP_Agent_Ability_Tool_Executor` or `agents/ability-call` are marked through `WP_Agent_Ability_Dispatcher::current_model_call()`, and `agents/resolve-pending-action` denies them unless the host opts the agent in with the `agents_pending_action_model_resolution_allowed` filter. Even when opted in, an agent cannot resolve an action it staged. `agents/ability-call` also refuses to dispatch `agents/list-pending-actions`, `agents/get-pending-action`, and `agents/resolve-pending-action` by default (`agents_ability_call_excluded` filter).

The resolver receives `WP_Agent_Resolution_Actor` as its third argument. It records an explicit host turn actor or, if absent, the canonical principal owner (`actor_type` and `actor_key`; both are null if unknown). It also records `auth_source`, `acting_user_id`, `effective_agent_id` (null when no agent is involved), `autonomous` (from the principal's autonomy policy), `request_context`, and `resolved_at` (UTC from the substrate clock). A represented user ID or `autonomous: false` is not evidence of a browser session; check `auth_source` for that distinction.

The ability removes top-level actor fields and the reserved keys `actor`, `resolution_actor`, `resolver`, `provenance`, `principal`, `owner_type`, and `owner_key` from `payload` and `context`. All remaining values, including nested data, are still untrusted. Resolvers own authorization, handler dispatch, and audit persistence, using only the actor for provenance. Keep the actor snapshot in private audit data, not public ability responses.

**Migration (pre-1.0, breaking):** Replace `string $resolver` with `WP_Agent_Resolution_Actor $actor` in resolver implementations, including Data Machine's `PendingActionStoreAdapter`. Drop the `resolver` ability input from calling clients and from any downstream resolve ability schema. If the downstream ability invokes the adapter directly, construct the actor from its authenticated principal, or delegate to the canonical ability. The store interface and persisted record shape are unchanged: an adapter can derive a legacy `resolver` column from the actor's type/key and store `$actor->to_array()` separately in `resolution_metadata`. Do not merge caller fields into that snapshot.

## Operational failure behavior

- Connector validation can silent-skip or return user-facing errors.
- Missing Abilities API or missing ability registrations return `WP_Error` from connector and workflow handlers.
- Bridge pending items are not deleted by best-effort delivery; `ack()` is the removal boundary.
- Workflow recorder-start failure prevents step execution; per-step failures short-circuit unless `continue_on_error` is enabled.
- Absent Action Scheduler means scheduled bridges no-op rather than hard-failing the substrate.

## Future coverage

Future pages should add full method-level references for bridge queue item fields, workflow spec/run-result fields, Action Scheduler bridge hooks, and transcript store methods. This bootstrap documents the integration contracts and operational lifecycle required to implement consumers safely.
