# agent-leaf-on-demand

## ADDED Requirements

### Requirement: The every-page agent leaf bundle carries only its registration

The script Hermiq attaches to every Nextcloud page for the agent integration
leaf SHALL register the leaf descriptor without loading Vue or the leaf's
components; those SHALL load when a host first mounts the leaf.

#### Scenario: A page without the agent leaf

- **GIVEN** a Nextcloud page that renders no object with the agent leaf
- **WHEN** the page loads
- **THEN** the leaf is registered and its Vue app chunk is not requested

#### Scenario: A host mounts the leaf

- **WHEN** a host calls the descriptor's `mount(el, props)`
- **THEN** the app chunk loads and the chat (single-entity) or run widget (detail-page, dashboards) renders in `el` as before

#### Scenario: Unmounted while loading

- **GIVEN** a `mount(el)` whose app chunk is still loading
- **WHEN** the host calls `unmount(el)`
- **THEN** nothing renders in `el` once the chunk arrives
