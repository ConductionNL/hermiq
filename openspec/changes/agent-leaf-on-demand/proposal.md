# Proposal: agent-leaf-on-demand

## Why

`hermiq-agent-leaf.js` is attached to EVERY Nextcloud page (`Util::addInitScript`),
so the agent integration leaf registers wherever an OpenBuild app renders the
OpenRegister integration registry. It imported Vue and both leaf components
statically: 291 KB of script parsed and run on every page of every app, while
most pages never render an object with the agent leaf.

## What

The every-page bundle keeps only the registration (the descriptor with
`mount`/`unmount`). Vue and the two components load as an async chunk
(`src/integration-leaf-app.js`) when a host first mounts the leaf. An unmount
while that chunk loads leaves the element empty.
