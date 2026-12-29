# Changelog

## 1.7.0 (2026-12-29)

### Fixed

- The plugin never started profiling in a real Joomla: it read the application from a property that Joomla keeps private.

### Added

- Sending modes `database` and `file`: a page only saves its trace, and many traces are sent in one request. The default, sending each trace at once, is unchanged.
- A scheduled task, *Perfbase: send buffered traces*, and the console commands `perfbase:sync` and `perfbase:clear`.
- The console command `perfbase:show` prints the newest waiting trace without sending it.
- The table `#__perfbase_traces` (MySQL, MariaDB and PostgreSQL), created on install and update and removed on uninstall.

### Changed

- The list of running programs is no longer recorded by default, and the description of the server has its own flag, `TrackHost`, which is on. A site still on the old default, `16775265`, is treated as the new one, `33028193`; any other value is kept. Requires `perfbase/php-sdk` 1.11.
- The plugin subscribes to Joomla's events as a `SubscriberInterface`.
