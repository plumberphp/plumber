---
title: "One header, two problems: ETags and lost updates"
description: "An ETag names a resource's version. Sent back in If-None-Match it skips an unchanged download; in If-Match it stops two editors overwriting each other."
publishedAt: 2027-01-13
tags: [http, concurrency]
coverAlt: "A pipe runs through a copper gate valve. A copper tag hangs from the valve's wheel on a short chain, and a gauge stands on a riser beside it."
references:
  - title: "RFC 9110, HTTP Semantics: 13. Conditional Requests"
    url: https://www.rfc-editor.org/rfc/rfc9110#section-13
    kind: rfc
    note: "If-Match and If-None-Match, how they are evaluated, and in which order."
  - title: "RFC 9110, HTTP Semantics: 8.8.3. ETag"
    url: https://www.rfc-editor.org/rfc/rfc9110#section-8.8.3
    kind: rfc
    note: "What an entity tag is, strong against weak, and why the comparison is byte for byte."
  - title: "RFC 9110, HTTP Semantics: 15.4.5. 304 Not Modified"
    url: https://www.rfc-editor.org/rfc/rfc9110#section-15.4.5
    kind: rfc
  - title: "RFC 9110, HTTP Semantics: 15.5.13. 412 Precondition Failed"
    url: https://www.rfc-editor.org/rfc/rfc9110#section-15.5.13
    kind: rfc
  - title: "RFC 6585: 3. 428 Precondition Required"
    url: https://www.rfc-editor.org/rfc/rfc6585#section-3
    kind: rfc
    note: "The status for a server that refuses an unconditional write, written for exactly the lost-update problem."
  - title: "W3C: Detecting the Lost Update Problem Using Unreserved Checkout"
    url: https://www.w3.org/1999/04/Editing/
    kind: paper
    note: "The 1999 note that describes the lost update and the ETag plus If-Match fix this post builds on."
  - title: "MDN: HTTP conditional requests"
    url: https://developer.mozilla.org/en-US/docs/Web/HTTP/Guides/Conditional_requests
    kind: docs
    note: "Revalidation and optimistic locking side by side, with the request and response headers of each."
  - title: "Plumber PHP cookbook: HTTP caching"
    url: https://plumberphp.dev/cookbook/http-caching
    kind: docs
    note: "The recipe this post tells, with the tested controller, presenter and repository."
---

<llm-only>

# One header, two problems: ETags and lost updates

</llm-only>

A mobile app reloads a user's profile every minute and downloads the same JSON every time. Two support agents change
the same user's email a few minutes apart, and the first change disappears without anyone being told. The two look
unrelated. Both come from the server not knowing which version of the resource the client holds, and one response
header fixes both: `ETag`.

## A version number is a good tag

An ETag is an opaque string the server picks for one version of a resource. The client keeps it and sends it back;
the server only compares. Anything that changes whenever the resource changes will do, and the example app has a
counter for it: the `users.version` column, which starts at 1 and which every `UPDATE` of a user raises by one. The
tag is that number in quotes:

```php
public static function etag(User $user): string
{
    return "\"{$user->version}\"";
}
```

User 7 at version 3 goes out as `ETag: "3"`. Nothing is hashed or rendered to get it. A resource without such a
column can hash its response body instead: the server then renders every time, but the transfer is still saved.

## Reading: 304 Not Modified

A client that kept the tag sends it back in `If-None-Match` on its next read. `show()` compares it before it presents
anything:

<<< @/examples/app/src/Http/Controller/UserResourceController.php#show{php}

On a match the answer is `304 Not Modified`: the `ETag` again, and no body. The client goes on using its copy. The row
is still read, since the version lives in it, so what you save is the presenting, the encoding and the bytes on the
wire. For a phone on a weak connection the bytes are the part that counts.

<BlogImage id="etags-and-lost-updates/revalidate" alt="Two lanes, client and server. The first GET is answered 200 with ETag 3 and the user's JSON. The second GET sends If-None-Match 3 and is answered 304 with ETag 3 and no body." caption="The second read sends back the tag it kept. Same version: a 304, headers only." />

The example's test pins it: the first `GET /v1/users/1` gets `ETag: "1"`, the second, with `If-None-Match: "1"`, gets a
304 and an empty body.

## Writing: the update nobody sees lost

Now the two agents. Both open user 7 at version 1. Agent A changes the email to `ada@new.example` and saves. A few
minutes later agent B, from a screen loaded before A saved, changes it to `ada@work.example`. Both requests get a 200.
The row holds B's address, A's is gone, and neither of them was told there was anything to decide.

<BlogImage id="etags-and-lost-updates/lost-update" alt="Two lanes, agent A and agent B, around the user's version. Both read version 1. A's PATCH answers 200 and the version becomes 2. B's PATCH, made from version 1, also answers 200 and the version becomes 3: A's change is overwritten." caption="Without a precondition both saves succeed. The second was made against version 1, and nobody knows." />

Each request was valid on its own. What the server never learned is that B's change was made against version 1, which
by then was no longer current.

## If-Match: only if it's still the version I read

The fix is the same tag going the other way. The client sends the ETag it read in `If-Match`, and the server applies
the change only if that still names the current version. The example's `PATCH /v1/users/{id}`, and the lifecycle
actions (suspend, reactivate, close), run through `unchanged()` first:

<<< @/examples/app/src/Http/Controller/UserResourceController.php#preconditions{php}

Two refusals come out of it:

- No `If-Match` at all: `428 Precondition Required`, "Send If-Match with the ETag of the user you changed." The header
  isn't optional. A client that forgot it would otherwise get last-write-wins without knowing, so the server refuses.
- An `If-Match` naming another version: `412 Precondition Failed`, by way of the same `VersionMismatch` error the
  repository returns. Its `ETag` header names the current version, and its detail says "User 7 changed since you read
  it: fetch it again, then retry."

`matches()` takes `*` or a comma-separated list of tags, the two forms both headers allow. Replayed with the header,
A sends `If-Match: "1"` and gets a 200 with `ETag: "2"`. B sends `If-Match: "1"` too and gets the 412.

<BlogImage id="etags-and-lost-updates/if-match" alt="The same two lanes. A's PATCH with If-Match 1 answers 200, ETag 2. B's PATCH with If-Match 1 answers 412, ETag 2, and the version stays 2. B reads the user again, sees A's address, and sends its PATCH with If-Match 2: 200, ETag 3." caption="B's stale save is refused with a 412. B reads version 2, sees A's change, and saves knowingly." />

The whole exchange, the 304, the 412 and the 428, step by step (press play):

<ArchifyDiagram name="blog/etags-and-lost-updates/etag-versions.story" title="One ETag: a 304 for a repeat read, a 412 for a stale write, a 428 for none" :height="640" />

## The check and the write, in one statement

`unchanged()` compares against the user that `GetUser` read a moment earlier. Two workers can both pass that check
with the same `If-Match: "1"` before either writes: the read-then-write gap from
[Two buyers, one unit left](/blog/two-buyers-one-unit-left). It matters even for a `PATCH` that names one field,
because `UpdateUser` fills the other attributes from the user it read and the `UPDATE` writes them all. It is closed the
same way as the stock was, by letting the statement check the version itself:

<<< @/examples/app/src/User/Repository/PdoUserRepository.php#update{php}

`AND version = :version` is the decision, and the database makes it while it holds the row. The second worker's
`UPDATE` matches nothing. The repository reads the user back to say why: it's gone (`UserNotFound`, a 404) or its
version moved on (`VersionMismatch`, the same 412 as above). `#[\NoDiscard]` makes PHP warn about a call that drops the
`Result`, so a stale write can't be ignored by accident.

So there are two checks, and neither is redundant. The `If-Match` comparison catches the agent who read the user
minutes ago, before the request touches the database again. The `WHERE` catches two requests that read the same
version in the same millisecond. The test for the pair: a `PATCH` without the header gets 428, the first with
`If-Match: "1"` gets 200 and `ETag: "2"`, and a second one with `If-Match: "1"` gets 412 and `ETag: "2"`.

## After a 412

A 412 is an answer, not a glitch to retry blindly with the same tag. The client fetches the resource again, which
brings the new body and the new tag, reapplies its change and sends it with the new `If-Match`. Whether to reapply
silently or to show the person what changed depends on the field: a list of tags can often be merged, an email address
shouldn't be guessed. Either way the decision is now made with the current version in hand, and that is all the header
promises.

## Where to go next

- [HTTP caching](/cookbook/http-caching): the recipe this post is built on.
- [Stream a large feed](/cookbook/stream-a-large-feed): a weak ETag and `Last-Modified`, for content that changes
  while it downloads.
- [Two buyers, one unit left](/blog/two-buyers-one-unit-left): the conditional `UPDATE`, applied to stock.
- The source:
  [`UserResourceController.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/Http/Controller/UserResourceController.php),
  [`PdoUserRepository.php`](https://github.com/plumberphp/plumber/blob/main/examples/app/src/User/Repository/PdoUserRepository.php)
  and [the tests](https://github.com/plumberphp/plumber/blob/main/examples/app/tests/Feature/JsonApiUsersTest.php)
  that pin the 304, the 428 and the 412.
