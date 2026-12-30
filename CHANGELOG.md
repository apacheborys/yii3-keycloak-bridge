# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.2.0] - 2026-12-30

### Added

- The catch-up and the reconcile on a schedule (keycloak-cluster TDD-007, on keycloak-bridge-core 0.3):
  - both take a lock per realm through the app's `Yiisoft\Mutex\MutexFactoryInterface`
    (`Events\YiiMutexJobLock`), or its own `JobLockInterface`. A run that finds it held is skipped and exits 0;
  - each run's outcome is kept in the cache (`JobStatusStoreInterface`, a DI entry);
  - `keycloak:events:status [--job=] [--realm=] [--max-age=30m]` exits 1 when no run succeeded within the age;
  - without a lock the commands warn, and so does `keycloak:check`;
  - a cron recipe in the README.

### Changed

- Requires keycloak-bridge-core `^0.3`, keycloak-psr15-middleware `^0.1.3` and `yiisoft/mutex` `^1.1`.
- The catch-up reads its cursor under the lock. A missing starting point is recorded as a failure, so
  `keycloak:events:status` shows it.

### Documentation

- The README says what the check answers while Keycloak is down (keycloak-cluster post-M7 audit C5).

## [0.1.0] - 2026-12-30

### Added

- The bridge (keycloak-cluster TDD-006 §4.4), on keycloak-bridge-core 0.2's `BridgeServices` and
  keycloak-psr15-middleware 0.1.2 (its answer to a request without a token is the other apps'):
  - `yiisoft/config` params, DI definitions and the events route; the keys and defaults of the Laravel bridge,
    under `apacheborys/yii3-keycloak-bridge`, with `security.user` (`token` or `repository`) and `cache`;
  - the PSR-15 middleware with the identity where `yiisoft/auth` puts it: a `KeycloakIdentity` from the token, or
    the app's `IdentityRepositoryInterface`; `KeycloakAuthenticationMethod` for `Composite`;
  - the commands `keycloak:check`, `keycloak:bootstrap`, `keycloak:signing-keys:refresh`,
    `keycloak:users:export`, `keycloak:events:catch-up` and `keycloak:events:reconcile`;
  - `ExportableUserSourceInterface`, the users the export reads;
  - the app's PSR-16 cache through the client's `SimpleCachePool`, its PSR-14 dispatcher for the events, and Guzzle
    when the container has no PSR-18 client;
  - `CatchUpCursorStoreInterface` as a DI entry, the cache store by default, as the Laravel bridge binds it.

[Unreleased]: https://github.com/apacheborys/yii3-keycloak-bridge/compare/0.2.0...HEAD
[0.2.0]: https://github.com/apacheborys/yii3-keycloak-bridge/compare/0.1.0...0.2.0
[0.1.0]: https://github.com/apacheborys/yii3-keycloak-bridge/releases/tag/0.1.0
