# Changelog

All notable changes to this project are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses [Semantic Versioning](https://semver.org/).

## [Unreleased]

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

[Unreleased]: https://github.com/apacheborys/yii3-keycloak-bridge/compare/0.1.0...HEAD
[0.1.0]: https://github.com/apacheborys/yii3-keycloak-bridge/releases/tag/0.1.0
