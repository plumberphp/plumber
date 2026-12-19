---
description: "Check API keys and their scopes on a route group, and send CORS headers to the browser origins you allow, on error responses too."
---

# Auth and CORS

Put `Authenticate` on a route group and `RequireScope` behind it. A known Bearer key puts its `Principal` on the
request; a missing or unknown key is a 401, a key without the scope a 403.

<<< @/examples/app/bootstrap.php#v1{php}

<ArchifyDiagram name="api-pipeline" title="The /v1 middleware chain: guards in order, each with its own early answer" :height="420" />

<<< @/examples/app/src/Extension/ApiAuth/Middleware/Authenticate.php#authenticate{php}

<<< @/examples/app/src/Extension/ApiAuth/Middleware/RequireScope.php#scope{php}

- `API_KEYS` lists `name:key:scope scope;…` entries. `ApiKeys` keeps only a SHA-256 of each key and finds the
  presented one by its hash, so no secret is compared byte by byte.
- The caller travels on the request. A property of the middleware, built once per worker, would still name the
  previous caller in [worker mode](/guide/worker-mode).

## CORS

Add `Cors` with `outerMiddleware()`. Outside the error handling, it puts its headers on a 404 or a 500 too, so the
browser lets the client read them, and it answers a preflight `OPTIONS` before routing.

<<< @/examples/app/bootstrap.php#cors{php}

<<< @/examples/app/src/Http/Middleware/Cors.php#process{php}

Full code: [`Authenticate.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Extension/ApiAuth/Middleware/Authenticate.php),
[`RequireScope.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Extension/ApiAuth/Middleware/RequireScope.php),
[`ApiKeys.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Extension/ApiAuth/ValueObject/ApiKeys.php),
[`Cors.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Http/Middleware/Cors.php).
