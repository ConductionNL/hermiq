---
example: true
capability: observability
status: example
built_by: openspec/changes/example-change
---

# Observability Specification

> ⚠️ **EXAMPLE SPEC** — This spec lives in the `nextcloud-app-template` repository
> as a demonstration of the OpenSpec format. It describes the behaviour of
> `lib/Controller/MetricsController.php` + `lib/Controller/HealthController.php`
> in the template's own code. Apps built from this template MUST keep the two
> endpoints (admin metrics, public health) per ADR-006 and may extend the set
> of published metrics beyond the template's stub values.

## Purpose

Every template-derived app MUST expose two observability endpoints per ADR-006:

- `GET /api/metrics` — Prometheus text-exposition format, admin-only. Always
  publishes at minimum an `{app_id}_info` gauge and an `{app_id}_health_status`
  gauge.
- `GET /api/health` — JSON health summary, public (no auth), returns HTTP 200
  when dependencies are healthy and HTTP 503 when one or more dependencies are
  missing.

The two endpoints are deliberately different in audience: metrics are for
operators scraping with a Prometheus server; health is for external probes
(Kubernetes liveness, load-balancer readiness, blackbox exporters) that need
to work without credentials.

## Requirements

### Requirement: Prometheus metrics endpoint (admin only) (REQ-OBS-001)

The system MUST expose `GET /api/metrics` returning Prometheus text exposition
format (`Content-Type: text/plain; version=0.0.4`). The endpoint MUST be
restricted to admin users (no `#[NoAdminRequired]`). The response MUST include
at minimum two gauge metrics: `{app_id}_info` (static labels for app id and
version) and `{app_id}_health_status` (1 when healthy, 0 when degraded).

#### Scenario: Admin scrapes metrics

- GIVEN Prometheus is configured to scrape with an admin-scoped credential
- WHEN a scrape request hits `MetricsController::index()`
- THEN the system MUST return HTTP 200 with `Content-Type` `text/plain; version=0.0.4`
- AND the response body MUST contain an `hermiq_info{app="hermiq",version="<v>"} 1` line
- AND the response body MUST contain a `hermiq_health_status <0-or-1>` line
- @e2e exclude covered by MetricsControllerTest::testExposesHealth (phpunit)

#### Scenario: Non-admin scrape attempt

- GIVEN a non-admin authenticated user or an unauthenticated scrape
- WHEN the request reaches the controller
- THEN the Nextcloud framework MUST reject per the default admin gate (the controller itself does not need a secondary check)
- AND no metric data MUST be emitted
- @e2e exclude covered by MetricsControllerTest::testTheScrapeKeepsTheDefaultAdminGate (phpunit)

#### Scenario: Metric computation throws

@e2e exclude covered by MetricsControllerTest::testAFailureIsAnEmpty500 (phpunit)


- GIVEN an internal error while gathering metric values
- WHEN the controller catches the exception
- THEN the system MUST log the exception server-side with full context
- AND the response MUST be HTTP 500 with a static generic error message (per ADR-005)

### Requirement: Health check endpoint (public) (REQ-OBS-002)

The system MUST expose `GET /api/health` as a **public** endpoint
(`#[PublicPage]` + `#[NoCSRFRequired]`) returning a JSON object summarising the
app's health and its external dependencies. The status code MUST be 200 when
all required dependencies are present, 503 when one or more are missing.

#### Scenario: Dependencies healthy

- GIVEN OpenRegister is installed and enabled
- WHEN a probe sends `GET /api/health`
- THEN the system MUST return HTTP 200
- AND the JSON body MUST include `status: "ok"`, `app: "hermiq"`, `version: "<v>"`, and `dependencies: { "openregister": true }`
- @e2e exclude covered by HealthControllerTest::testTheThreeAnswers (phpunit)

#### Scenario: A required dependency is missing

@e2e exclude covered by HealthControllerTest::testTheThreeAnswers (phpunit)


- GIVEN OpenRegister is not installed or not enabled
- WHEN the probe request is handled
- THEN the system MUST return HTTP 503
- AND the JSON body MUST include `status: "degraded"` and `dependencies.openregister: false`

#### Scenario: Health check itself throws

@e2e exclude covered by HealthControllerTest::testTheThreeAnswers (phpunit)


- GIVEN a runtime error while gathering health data
- WHEN the exception reaches the controller
- THEN the system MUST log server-side with full context
- AND the response MUST be HTTP 500 with a static generic message (per ADR-005)
- AND the response body MUST NOT leak exception detail

### Requirement: Chat reports whether its model provider is ready (REQ-SPCOV-012)

The system SHALL answer `GET /api/chat/health` with whether a chat provider is configured
and can be reached, so the companion and the connections page can show if chat works. The
answer SHALL hold no credential or endpoint secret.

Rows: `op-health`. Board: `hermiq/HmConnections`.

#### Scenario: A provider is configured
@e2e exclude covered by ChatHealthControllerTest::testHealthOkWhenProviderConfigured (phpunit; a configured provider answers 200 with status "ok" and the chat and stream capabilities); answering another status for it fails the test
- **GIVEN** a configured chat provider that answers
- **WHEN** the companion requests `GET /api/chat/health`
- **THEN** the answer is 200 with status "ok"
@e2e exclude an API answer, not a page; proven by tests/Unit/Controller/ChatHealthControllerTest.php (testHealthOkWhenProviderConfigured) (phpunit)

#### Scenario: No provider is configured
@e2e exclude covered by ChatHealthControllerTest::testHealthUnconfiguredIsStillHealthy and ::testNoAnswerHoldsAnyCredentialOrEndpoint (phpunit; no provider answers 200 with status "unconfigured" and no capabilities, and neither this answer nor the configured or failing ones carry the provider's key or endpoint); adding either to an answer fails the test
- **GIVEN** no chat provider is configured
- **WHEN** the companion requests `GET /api/chat/health`
- **THEN** the answer says chat is not configured and holds no secret
@e2e exclude an API answer, not a page; proven by tests/Unit/Controller/ChatHealthControllerTest.php (testHealthUnconfiguredIsStillHealthy, testHealthAnswerHoldsNoSecret) (phpunit)

#### Scenario: The connections page shows chat health with each dependency
- **GIVEN** a functional administrator at Gemeente Zuiddrecht, with Ollama answering and the speech service not reachable
- **WHEN** they open the connections page in Hermiq
- **THEN** the page shows whether chat works, above a list of the AI provider, the default model, OpenRegister, Talk, the speech service and web search, each with its own state and the time it was checked
- **AND** the speech service row says it does not answer, and no row shows a key or secret
@e2e exclude the block's rendering is proven by tests/vitest/chat-health-block.spec.js (vitest)
