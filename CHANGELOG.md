# Changelog

## Unreleased

### Fixed

- The plugin never started profiling in a real Joomla: it read the application from a property that Joomla keeps private.

### Added

- Sending modes `database` and `file`: a page only saves its trace, and many traces are sent in one request. The default, sending each trace at once, is unchanged.
- A scheduled task, *Perfbase: send buffered traces*, and the console commands `perfbase:sync` and `perfbase:clear`.
- The console command `perfbase:show` prints the newest waiting trace without sending it.
- The table `#__perfbase_traces` (MySQL, MariaDB and PostgreSQL), created on install and update and removed on uninstall.

### Changed

- The plugin subscribes to Joomla's events as a `SubscriberInterface`.
