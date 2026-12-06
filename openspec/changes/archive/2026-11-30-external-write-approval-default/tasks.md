## Tasks

### 1. Default confirmation for granted external writes

- [x] 1.1 `FacadeToolInvoker::classifyTool()` falls back to `defaultClassification()` when the policy has no entry: `confirm` for a granted tool that is write/destructive AND resolves to reach `external`, else `auto`
- [x] 1.2 Unit tests: granted external write confirms; the same grant with `#noapproval` dispatches; an explicit policy `auto` dispatches; a granted external read and a granted instance write dispatch; an un-granted external write still meets the approval gate; a turn without an approval service is unchanged

Acceptance criteria
- Write and reach come from OpenRegister's `ToolGrantResolver` / `ToolReachResolver`, the classifiers default-deny and the approval gate already read
- No test of the existing gate, waiver or policy paths changes its expectation
