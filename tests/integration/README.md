# Integration Tests (Newman / Postman)

This directory contains Newman/Postman test collections for API integration testing.

## Enabling in CI

In `.github/workflows/code-quality.yml`, set:

```yaml
enable-newman: true
```

## Running locally

```bash
npm install -g newman
newman run tests/integration/hermiq.postman_collection.json \
  --env-var base_url=http://nextcloud.local \
  --env-var admin_user=admin \
  --env-var admin_password=admin
```

The variable names (`base_url`, `admin_user`, `admin_password`) match what the CI workflow passes.
In CI the server runs on `http://localhost:8080` (PHP built-in server); locally use `http://nextcloud.local`.

## Structure

Add your Postman collection JSON files to this directory. The CI runner picks up
all `*.postman_collection.json` files automatically.

## hermiq-api-read and hermiq-api-write-guards (route reach)

These two collections call every route in `appinfo/routes.php`: all 310 `/api`
routes plus `/public/{channelToken}` (measured 7 Dec 2026 on a clean NC34 +
PG16 with openregister main). `00 setup` creates the non-admin user
`newman-reach-user` and an app password per user (an app password skips the slow
login-password hash on every request); `99 teardown` revokes them. Per route:

- **read (GET)**: the admin answer (status and body shape; a made-up id gives the
  404/400 error path), an anonymous call that must be refused (401/403) and return
  no data (health, OpenAPI, chat health and the public channel routes assert their
  anonymous answer), and the non-admin answer (403 where admin-only).
- **write (POST, PUT, PATCH, DELETE)**: an anonymous call with an empty body that
  must be refused (or the public route's 400/404); a non-admin call with an empty
  body (403, or its 400/404); and, where the route takes an id, the admin call with
  a made-up id asserting the error path (made twice, same answer). A write without
  an id is never called as admin, and a write that succeeded when probed is left out.
- `GET /api/skills/github/search` and `GET /api/agent-templates/github/search`
  query github.com live, so only their anonymous refusal is asserted.

Regenerate both from a probe of a live instance rather than editing them by hand.

### Bugs found and fixed: 500 for a made-up id (7 Dec 2026)

The 38 routes that answered 500 to a made-up id now answer 404 for admin and
non-admin, and those calls are in the collections. `ApiContractMiddleware::afterException`
answers an unknown OpenRegister object (`DoesNotExistException`) on the API
with a 404 problem response instead of Nextcloud's HTML 500 page. The catch-alls
in the skill, skill marketplace, skill merge, agent template and AI feature
controllers let it through. Ownership guards that already answered
`{"error": "Not found"}` are unchanged. `POST /api/agent-templates/{id}/instantiate`
for an unknown template is now 404 (was 400).

Also: `GET /api/mcp/run` and `DELETE /api/sessions/{uuid}/shares/{type}/{id}`
answer 405 to every caller (asserted as they behave today).
