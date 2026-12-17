# Changelog

All notable changes to this plugin are documented in this file.

## [Unreleased]

### Added
- General settings tab: choose to show the transfer as a side tab (default) or as a button in the ticket timeline.
- Entity options to block solving a ticket while it keeps the default transfer category or the default transfer group.
- Changes to the General settings are written to `transferticketentity.log` with the user, the previous value and the new value.
- Release packages built from tags, with the download link in `transferticketentity.xml`.

### Changed
- Solved and closed tickets can no longer be transferred.
- In the transfer confirmation dialog, Cancel is on the left and Confirm on the right.
- Each entity keeps a single transfer configuration.
- The transfer form only loads the entities that accept transfers.
- Plugin links point to this repository, and the declared GLPI compatibility is 11.0.0 to 12.0.99.
- Translations completed for all shipped languages.
- Maintenance adjustments to permissions, validations and messages.

## [1.4.2] - 2026-11-06

### Added
- Ticket transfers are recorded in the GLPI events and in `transferticketentity.log`, readable in the GLPI log viewer.

### Changed
- Transfer wording updated in several languages.

## [1.4.1] - 2026-11-05

### Added
- Expand and collapse entity groups in the settings lists; the list filter is kept between views.
- Portuguese (Brazil) description and tags.

### Fixed
- Group assignment during the transfer.

## [1.4.0] - 2026-11-03

### Added
- Category selection during the transfer, with an optional default category per entity.
- Option to keep or remove the SLA after the transfer.
- Filter for the settings lists.

### Changed
- Entities and groups sorted by name in the transfer form.

### Fixed
- SLA handling during the transfer on GLPI 11.

## [1.3.2] - 2026-10-26

### Added
- Groups settings tab.

### Changed
- The default assigned group can no longer be selected as a source group.

## [1.3.1] - 2026-10-26

### Added
- Plugin settings screen to apply entity, profile and group settings in bulk.
- Default assigned group for transferred tickets.

### Changed
- Rewritten for GLPI 11.
