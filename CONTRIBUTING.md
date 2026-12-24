# Contributing

We welcome contributions to the Cycle DBAL project. Whether you're looking to fix bugs, add new features, or improve documentation, your help is appreciated. Please follow the guidelines below to ensure a smooth contribution process.

Before submitting your pull request, ensure that your changes adhere to the following principles:

- Keep It Simple, Stupid (KISS)
- Follow PSR-12 coding standards
- Use `declare(strict_types=1);` at the beginning of all PHP files
- Include tests with your code to verify your changes

Feel free to join our **Discord** server for advice or suggestions: 🤖 [SpiralPHP Discord](https://discord.gg/spiralphp)

<br>

## 🛠️ Setting Up for Development

### → Testing Cycle DBAL

To set up a local development environment for testing:

1. Clone the `cycle/database` repository.

    ```bash
    git clone git@github.com:cycle/database.git
    ```
2. Install the dependencies and start the test databases (MySQL, Postgres and SQL Server in Docker):

    ```bash
    composer install
    composer db:up
    ```

3. To run the full test suite on [Testo](https://github.com/php-testo/testo):

    ```bash
    composer test
    ```

4. For a quicker run that needs no Docker, the unit tests and SQLite:

    ```bash
    composer test:unit
    composer test:sqlite
    ```

    `composer test:mysql`, `test:postgres` and `test:sqlserver` run one server driver;
    MariaDB is opt-in: `composer db:up -- mariadb`, then `composer test:mariadb`, which runs
    `Feature/Common/` and `Feature/MySQL/` against it. `composer db:down` stops the databases.

Tests live in `tests/`: `Unit/` needs no database, `Feature/Common/` runs on every driver and
`Feature/<Driver>/` on one driver only. To reproduce a reported issue, generate a case:
`composer test:new-case -- 123` writes `tests/Regression/Issue123`.

The benchmarks in `tests/Bench/` count instructions, cycles and memory with [Tally](https://github.com/phpstan/tally) instead of measuring time, and CI fails when a hot path does more work than its expected numbers allow. The Postgres ones need `composer db:up -- postgres`. Tally runs on Linux only: `composer bin tally install`, then `composer tally`. Take the expected numbers from the `tally-results` artifact of CI, not from your machine: `vendor/bin/tally accept <downloaded results>` writes them into the benchmarks.

### → Workflow

1. Fork the repository on GitHub.
2. Create a new branch on your fork for your feature, fix, or update.
3. Make your changes, commit, and push them to your branch.
4. Submit a pull request to the `2.x` branch of the original repository.

Please ensure that each pull request focuses on a single feature, fix, or update to maintain clarity and ease of review. 

<br>

## 📝 Contribution Checklist

- **Tests:** Your PR should include tests that cover your changes.
- **Code Quality:** Run `composer cs:fix` to ensure your code follows our coding standards and `composer psalm` for static analysis with [Psalm](https://psalm.dev).
- **Documentation:** Update the documentation to reflect your changes or additions.

<br>

## ✉️ Commit Message Guidelines

We follow the [Conventional Commits](https://www.conventionalcommits.org/en/v1.0.0/) specification. Commit messages should be structured as follows to ensure a clear and consistent project history:

**Allowed Prefixes:**

| Prefix     | Purpose                                                       |
|------------|---------------------------------------------------------------|
| `feat`     | Introduces a new feature                                      |
| `fix`      | Fixes a bug                                                   |
| `perf`     | Improves performance                                          |
| `docs`     | Documentation only changes                                    |
| `style`    | Code style changes (formatting, missing semi-colons, etc.)    |
| `deps`     | Updates dependencies                                          |
| `refactor` | Code changes that neither fixes a bug nor adds a feature      |
| `ci`       | Changes to our CI configuration files and scripts             |
| `test`     | Adding missing tests or correcting existing tests             |
| `revert`   | Reverts a previous commit                                     |
| `build`    | Changes that affect the build system or external dependencies |
| `chore`    | Other changes that don't modify src or test files             |

<br>

## 🔒 Reporting Security Vulnerabilities

If you discover a security vulnerability, report it privately via [GitHub Private Vulnerability Reporting](https://github.com/cycle/database/security/advisories/new), never in public issues. See the [security policy](https://github.com/cycle/.github/blob/main/.github/SECURITY.md).

<br>

## 🤝 Help Wanted

If you're looking for ways to contribute but are unsure where to start, consider the following areas:

- **Documentation:** Help us improve and expand our documentation to make it more comprehensive and easier to understand.
- **Architecture Changes:** Propose or implement improvements to the project's architecture to enhance its efficiency, scalability, or usability.
- **Performance Enhancements:** Identify and contribute improvements to make Cycle DBAL faster and more resource-efficient.
- **Feature Suggestions:** Have an idea for a new feature? Let us know or contribute code to make it happen.

For more specific tasks or if you're unsure where to start, check our [Open Issues](https://github.com/cycle/database/issues).

<br>

## 🙋‍♂️ Official Support

Cycle DBAL is maintained by [Spiral Scout](https://spiralscout.com/). For commercial support, contact [team@spiralscout.com](mailto:team@spiralscout.com).

<br>

## 🔖 Licensing

Cycle DBAL is available under the [MIT license](/LICENSE.md).

<br>

## 🌐 Community and Conduct

Please ensure your interactions in the project are respectful and inclusive. Read our [Code of Conduct](https://github.com/cycle/.github/blob/main/.github/CODE_OF_CONDUCT.md) for more information.
