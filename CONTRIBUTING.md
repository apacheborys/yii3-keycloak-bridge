# Contributing

Thanks for your interest in improving this project.

## Development Setup

The project is being set up (milestone M7). It will have the quality gates of keycloak-php-client and the
Symfony bundle: PHP-CS-Fixer, PHPStan, Rector, PHPUnit with a coverage floor, Infection and the dependency
analyser.

- PHP 8.4 is required.
- Yii3: the supported versions are set in `composer.json`.

## Contribution Workflow

1. Fork the repository.
2. Create a feature branch from `main`.
3. Make your changes with tests when applicable.
4. Run the checks locally before opening a PR.
5. Open a pull request with a clear description of:
   - problem being solved
   - approach taken
   - migration/security impact (if any)

## Commit Message Guidance

Use concise, imperative commit messages.

## Compatibility

Keep public APIs backwards compatible unless a breaking change is agreed; a change that breaks them is named in
`CHANGELOG.md` with its migration path.
