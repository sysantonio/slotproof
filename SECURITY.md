# Security and trust boundaries

Test schema changes and integration code against a disposable PostgreSQL instance before deployment. Keep database credentials, production reservations and customer records out of issues, fixtures and CI logs. Validate authorization and tenant isolation in the consuming application; database constraints alone do not provide those guarantees.

## Reporting a suspected vulnerability

Use GitHub private vulnerability reporting if available; otherwise request a private reporting channel without posting exploit material, secrets or customer data publicly. Provide a minimal reproducible example using synthetic data, the affected version or commit, and the expected and observed behavior.

Automated tests are not an independent security certification. This policy does not grant additional rights under the repository's LICENSE.
