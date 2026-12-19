---
description: "Turn a JSON request body into a typed value with a Result, and answer a 422 with one message per field."
---

# Validate input

Parse the body into a value object with a private constructor. Its factory returns `Ok` with the value, or `Err` with
one message per wrong field, so no handler reaches unchecked input:

<<< @/examples/app/src/User/Dto/NewUser.php#validate{php}

The handler gives each outcome its answer, field errors a 422:

<<< @/examples/app/src/Http/Controller/UserController.php#store{php}

- `JsonBodyParser`, global middleware in `bootstrap.php`, fills `getParsedBody()` from an `application/json` body.
  It answers malformed JSON with a 400 and a body over 128 KiB with a 413, before the handler runs.
- Check types, not only presence: JSON lets a client send an array where you expect text.
- `Validation::check()` adapts [Respect\Validation](https://github.com/Respect/Validation) to a `Result`, one
  message per field: `{"errors": {"email": "Email must be an email address"}}`.
- A taken email isn't invalid input. The `UNIQUE` key finds it, and the repository returns it as `EmailTaken`: a 409.
  See [errors and defects](/database/query#errors-and-defects).

Full code: [`NewUser.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/User/Dto/NewUser.php),
[`Validation.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Shared/Validation/Validation.php),
[`UserController.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Http/Controller/UserController.php).
