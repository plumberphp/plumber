---
description: "An author's note: why Plumber PHP exists, what it optimises for (stability, security, clarity, room to grow) and why it ships ready-made patterns for AI agents."
---

# Why Plumber PHP

*An author's note.*

Plumber PHP is just another framework among many. Most PHP applications built on a framework today use
Laravel or Symfony, and more and more code is written by AI agents rather than typed by people. A new micro-framework may matter
very little in that world, or not at all. I built it anyway, and this page says why.

## Where it comes from

Plumber PHP grew out of almost ten years of building software, and out of the many projects I have
worked on along the way. I have seen a lot of flawed solutions in that time. Some of them I wrote myself,
and fixing them taught me more than anything else did. Each mistake made the next attempt a little
better.

I'm not the best developer, and perhaps not even a good one, but I keep trying to be. This framework is
what that effort looks like today: the patterns I wish I'd had from the start, written down so that
others (and their agents) don't have to learn them the hard way.

## What it is for

Speed is not the goal. The [comparison with Slim and Flight](/reference/comparison) is there to show where
Plumber PHP stands, not to win. Those two were picked for one reason only: they are micro-frameworks, the
same kind of tool. Plumber PHP is held to four things before it is held to speed:

- **Stable.** Built once, safe for long-lived workers: designed and tested so that no state leaks between
  requests, and expected failures are values (`Result`), not surprises.
- **Secure.** The hostile-request checks pass by default, and they stay on even when they cost
  microseconds.
- **Easy to extend.** A feature that needs a server, a PHP extension or a dependency of its own is a
  separate package, not part of core.
- **Easy to understand.** Small, strictly typed, one type per file, and documented for the person (or
  the agent) who reads it next.

If a change makes Plumber PHP faster but harder to read or less safe, it doesn't go in.

## Why plumbing

Plumbers are skilled people. They don't reinvent the pipe at every job: they bring the right fittings and
know how they go together. That is the idea behind the name.

Plumber PHP was built with AI guidance for every part of it from the start: each package ships an
[agent skill](/guide/ai-agents), the docs are published as `llms.txt`, and an MCP server
lets an agent ask the running app about itself. The aim is ready-made patterns that an agent can follow
correctly, so that nobody has to build the same plumbing again and again.

The hard part is the balance. Every pattern added makes the framework easier to use and a little bigger;
every one left out keeps it minimal and leaves work to the user. Plumber PHP tries to ship only the
patterns that most JSON APIs need, and to keep everything else a package away.

## Not vibe-coded

One last thing: Plumber PHP is not a vibe-coded project. Quite the opposite. AI agents help write it, as
they help write most code today, but the design decisions are mine. Every change goes through strict
static analysis and the test suite in CI, where 98% line coverage is a hard gate. Security behaviour is
checked against a hostile-request suite, and changes that touch speed or memory are measured before and
after.
