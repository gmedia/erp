# app/Services/Assistant/: AI Assistant

## OVERVIEW

Chat that answers from ERP data the user may already see. Each turn runs in a queue worker. Tools read data or prefill a form, never write business data.

## STRUCTURE

```
Assistant/
├── AssistantOrchestrator.php      # One turn: prompt, model and tool loop, final status
├── AssistantRuntimeConfig.php     # Settings over config/assistant.php; remembers values, so create one per turn
├── AssistantTurnStreamBuffer.php  # Progress events in the cache; AssistantSseStreamResponder.php streams them
├── PersonPseudonymizer.php        # Names to P1, P2 and back, in memory for one turn
├── Llm/                           # LlmClient interface, HTTP client, FakeLlmClient, URL guard
├── Tools/                         # One class per tool, ToolRegistry, ContextualToolSelector, ReportLinkCatalog
├── Knowledge/                     # Search over docs/user-guide-*.md
├── Guard/                         # User lock, installation slots, daily token usage
└── Evaluation/                    # Golden set loader, runner, scoring
```

Elsewhere: setting keys in `app/Assistant/AssistantSettings.php`, routes in `routes/api/assistant.php`, tests in `tests/Feature/Assistant/` and `tests/Unit/Assistant/` (group `assistant`). `docs/ai-assistant-design.md` predates the code; where they differ, trust the code.

## FLOW

1. `AssistantTurnController::store`: owner check, LLM mode (422), then daily budget, per-user lock and installation slot (429 each). A later failure frees the locks.
2. One transaction saves the question (`done`) and an empty answer (`queued`), and dispatches `RunAssistantTurnJob` after commit. Reply: 202.
3. Job, on queue connection `assistant`: stops if already cancelled, claims the answer (`queued` to `running`), loads the user by id, runs the orchestrator. `finally` and `failed()` both free lock, slot and cancel flag. Answers stuck on `queued` usually mean no worker; locally run `sail artisan queue:work assistant --queue=assistant`.
4. Orchestrator builds system prompt, history, question. When setting `assistant_supports_tools` is off, no tools are offered and tool calls in the reply are ignored. Otherwise `ToolRegistry::toolsForUser()` keeps what the user may use. `ContextualToolSelector` picks relevant matches from that, in this order: guide search and report links, page tools, draft tools (explicit creation intent only), keyword tools — no filler for unused slots. `max_tokens` is sent from `assistant_max_output_units` (clamped 64–16384).
5. Loop: check cancel flag, check deadline, call the model. A reply without tool calls ends it.
6. Every tool call goes through `ToolRegistry::invoke()`, the only execution path: authorize again, validate arguments, run. Result goes to the model, redacted arguments to `assistant_tool_calls`.
7. A failed call doesn't end the turn. The model sees only `denied`, `invalid_arguments`, `not_found` or `error`, not your message.
8. End: names restored, answer saved only if still `running`, so cancel and finish can't both write. Client polls `assistant/messages/{message}/stream`; SSE needs config `assistant.sse_enabled`.

## ADD A TOOL

1. Class in `Tools/` extending `AbstractAssistantTool`, or a closer base: `AbstractBranchListTool` (oldest rows first unless your query sets an order), `AbstractDraftActionTool`. `inputSchema()` needs `'additionalProperties' => false`, or registration throws.
2. Permission: the one on the matching screen's route. `permissionsAny()` is OR; for AND override `authorize()`, as `ConsolidationSummaryTool` does.
3. Register in `app/Providers/AssistantServiceProvider.php`: `F1_TOOLS` if it reads, `F2_DRAFT_TOOLS` if it prefills.
4. Read tool: words in `KEYWORD_TOOLS`, routes in `PAGE_TOOLS`, both in `ContextualToolSelector`. Indonesian and English, single whole words, no phrases. Without a keyword or page match it is not offered (no filler).
5. Draft tool: `DRAFT_TOOLS` and `DRAFT_PAGES` instead, or it's offered like a read tool. Sent only when the question has an intent word (`buat`, `create`) plus a domain word or matching page. Add its type and route to `resources/js/lib/assistant-draft-prefill.ts`; the SPA drops unknown ones silently.
6. `AssistantToolPermissionMatrixTest`: fixture, scope map and, for a branch tool, a marker row per branch. Raise the fixed tool count there and in `tests/Feature/BusinessHealthCheck/BhcAiEnricherAndToolSecurityTest.php`.
7. Own test file, with a second company and a real result after `Auth::logout()`. The matrix proves neither: its branches share one company, and its no-user check can't fail (`not->toThrow(Throwable::class)` passes on any exception).
8. Optional: suggested prompt in `AssistantStatusService` (first 6 allowed are shown); eval case in `tests/assistant-golden/`, once the tool is in `GoldenSetLoader::TOOL_CATALOG` (size fixed by `GoldenSetSchemaTest`).

## LIMITS

| Limit | Value | Set in | Note |
|-------|-------|--------|------|
| Tool rounds | 4 per turn | config `assistant.max_tool_steps` | A round can hold several calls. A fifth round fails the turn |
| Whole turn | 90 s | config `assistant.timeout_total` | Checked only before each model call |
| Job | 120 s, one try | `RunAssistantTurnJob` | Hard stop, ends as `job_failed`. Locks and queue `retry_after` (180 s) must stay above it |
| One model call | 90 s | setting `assistant_timeout_total` | HTTP timeout. One retry, only before the first tool round |
| Tools offered | Up to 6 | `ContextualToolSelector::MAX_TOOLS_PER_TURN` | Relevant tools only, no filler; guide search and report links usually take two |
| History | 6 messages, 1000 characters each | `AssistantOrchestrator` | Question plus history: setting `assistant_max_context_units`, 16000 characters, not tokens |
| Rows per result | 20 | `ToolInvocationResult::MAX_ROWS` | Nothing enforces it, apply it yourself. Current list tools allow 50 |
| Draft actions | 5 per answer | `AssistantOrchestrator` | Extra ones are dropped silently |
| Turns at once | 1 per user, 4 per installation | config `assistant.max_installation_slots` | Below 4 counts as 4 |
| Per user | 6 messages a minute, 500000 tokens a day by default | limiter `assistant`, setting `assistant_daily_budget_units` | Budget is checked only before the turn; 0 means no limit |

## CONVENTIONS

- **Scope**: `scopeMode()` is a label; nothing enforces it at run time. Each tool limits its own queries with `ResolvesAssistantBranchScope`: `resolveStrictBranch()` first (403 for a foreign branch or no active employment), then `scopeToUserCompany()`. A null branch means all branches, so the company filter is always needed. Tables without `company_id`: `assistantBranchIds()`.
- **Label `branch`** if the tool reads branch data: the matrix runs its branch checks only on those. `BusinessHealthSummaryTool` says `none`, so it has its own security test.
- **Company**: the one of the user's employment, else the default company. The company picked in the app never reaches the job. Only `ConsolidationSummaryTool` reads across companies.
- **Worker**: no logged-in user, no request, default locale. Use the `$user` argument; `__()` ignores the conversation's language. For an Action that wants a FormRequest: `ToolRequestFactory::make()`, except with `ForcesBranchScopeOnReportRequest`, which reads `Auth::user()`.
- **Arguments**: the registry checks unknown keys, required, type and enum, top level only. Ranges, dates, item counts and nested fields are yours (`assertPositiveBranchId()`, `resolveLimit()`). Null passes, even for a required key.
- **Names**: `PersonPseudonymizer` hides them from the model only while `assistant_pseudonymize_people` is on (default off). It knows the user's own name and values under `PERSON_NAME_KEYS` in the orchestrator, such as `customer_name`; a plain `name` key goes out unmasked.
- **Stored**: question, answer with real names, draft actions, redacted arguments; never tool results. `redactArgumentsForLog()` hashes `query`, `search`, `q`, `text` and strings over 64 characters, so give free text one of those keys. `assistant:prune` and deleting a conversation leave `draft_actions` in place.
- **Links**: real SPA routes only. New report link: entry in `ReportLinkCatalog`, which checks every permission of that report (`ReportLinkTool` itself is visible with any one report permission). `AssistantSpaRouteParityTest` sees the catalog, guide links and single-quoted paths in `Tools/*.php`, not paths built at run time.
- **Model client**: `LlmClientException` never carries the API key, the Authorization header or the response body. `assistant.allow_cloud` is config only, never a setting. `Services/BusinessHealthCheck/BhcAiNarrativeEnricher.php` uses the same client, so a change reaches that report too.
- **Fakes**: `testing` always gets `FakeLlmClient`, whatever the driver setting. `sail artisan assistant:eval` defaults to replaying the expected answers; only `--provider=configured` asks the real model.

## ANTI-PATTERNS

- User data in a tool property. Registry and tools are singletons, so the worker carries it into the next user's turn.
- Raising setting `assistant_timeout_total` for longer turns. It's only the HTTP timeout; the deadline is config `assistant.timeout_total`, and the job dies at 120 s anyway.
- Expecting `assistant_supports_stream_usage` to change a turn. The orchestrator does not read it.
- Whole models or raw notes in a result. Pick columns, cut text with `truncateUntrustedText()`, leave out salaries, bank accounts and ID numbers.
