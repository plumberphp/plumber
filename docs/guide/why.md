---
description: "An author's note: why Plumber PHP exists, what it optimises for (stable, secure, easy to extend, easy to understand) and why it ships ready-made patterns for AI agents."
---

# Why Plumber PHP

Plumber PHP is just another framework among many. Most PHP applications use Laravel or Symfony, and more and more
code is written by AI agents. A new micro-framework may matter very little in that world. I built it anyway.

## Where it comes from

Plumber PHP grew out of almost ten years of building software. I have seen a lot of flawed solutions in that time,
some of them mine. I'm not the best developer, and perhaps
not even a good one, but I keep trying to be. This framework is the patterns I wish I'd had from the start,
written down so that others (and their agents) needn't learn them the hard way.

## What it is for

Speed is not the goal. The [comparison with Slim and Flight](/reference/benchmarks#compared-with-slim-and-flight)
shows where Plumber PHP stands, not how to win. It is held to four things before it is held to speed:

- **Stable.** Safe for long-lived workers, with expected failures as values (`Result`), not surprises.
- **Secure.** The hostile-request checks pass by default, even when they cost microseconds.
- **Easy to extend.** A feature that needs a server, a PHP extension or a dependency of its own is a package.
- **Easy to understand.** Small, strictly typed, one type per file, documented for whoever reads it next.

A change that makes it faster but harder to read or less safe doesn't go in.

## Why plumbing

Plumbers don't reinvent the pipe at every job: they bring the right fittings. That is the idea behind the name.
Each package ships an [agent skill](/guide/ai-agents), and an [MCP server](/mcp/) lets an agent ask the running
app about itself. Every pattern makes the framework easier to use and a little bigger, so it ships what most JSON APIs need.

## Not vibe-coded

AI agents help write Plumber PHP, but the design decisions are mine. Every change passes strict static analysis
and a test suite with a 98% line-coverage gate; security behaviour is checked against a hostile-request suite,
and changes that touch speed or memory are measured.
