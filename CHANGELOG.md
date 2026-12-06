# Changelog

## 2.1.1 — Unreleased

- CRUD lists now use the configured default sort when no sort is supplied and
  the session contains only empty sort values, or when there is no session.
  Non-string sort values are ignored.
- CRUD lists now support sorting by simple entity identifiers. The synthetic
  column for composite identifiers is excluded from sorting.

## 2.1.0 — 2026-11-27

- CRUD view responses now include an `action` array with the visible actions
  authorized for the displayed object. The array is empty when none are available.
- If your controller overrides `AbstractCrudController::getActions()`, add the
  optional third parameter `?object $object = null` to its signature and pass
  the object through when delegating to the parent.
