<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

## School Event Registration & QR-Based Attendance — Backend API (`backend/`)

> **Connected Project Context & Workspace Rules:**
> - [`../context.md`](../context.md) — System overview, 13 domain tables, 4 RBAC roles & demo credentials, and implementation status.
> - [`../AGENTS.md`](../AGENTS.md) & [`../.agents/rules/`](../.agents/rules/) — Non-negotiable domain invariants, backend conventions (`ActivityLog::log`, standard JSON envelope), and SQLite `:memory:` test safety rules.
> - [`../REST_API_Specification.md`](../REST_API_Specification.md) & [`../openapi.yaml`](../openapi.yaml) — Complete `/api/v1/*` REST API specification.
> - [`../System_Architecture_and_Database_Design.md`](../System_Architecture_and_Database_Design.md) — ER diagram, sequence/state diagrams, and MySQL 8.0+ DDL.
> - [`../School_Event_Attendance_SRS_v1.0.md`](../School_Event_Attendance_SRS_v1.0.md) — Software Requirements Specification (v1.1 baseline).
> - [`../Project_Plan.md`](../Project_Plan.md) & [`../Project_Implementation_Plan.md`](../Project_Implementation_Plan.md) — Agile sprint status & implementation plan.

### Quick Commands
- **Start local API server:** `php artisan serve --host=127.0.0.1 --port=8000`
- **Run test suite (SQLite `:memory:`):** `php artisan test`
- **Auto-close expired events & auto-checkout forgotten check-outs:** `php artisan attendance:auto-checkout`
- **Run Laravel scheduler tick (includes `attendance:auto-checkout` every minute):** `php artisan schedule:run`

### Scheduled Tasks & Lazy Convergence
`backend/routes/console.php` schedules `attendance:auto-checkout` every minute (via `App\Services\AttendanceTimeoutService`) alongside event reminder jobs, `auto-close-events`, and the daily 30-day notification purge. For deployments without an always-on cron worker (e.g., Render free tier), `Event::syncExpiredEvents()` and `$event->checkAndTransitionStatus()` also run lazily on event, attendance, and report reads/exports so expired events transition to `completed` and unchecked-out attendees are automatically checked out at the event's scheduled `end_time` (`auto_checked_out = true`).

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Laravel is a web application framework with expressive, elegant syntax. We believe development must be an enjoyable and creative experience to be truly fulfilling. Laravel takes the pain out of development by easing common tasks used in many web projects, such as:

- [Simple, fast routing engine](https://laravel.com/docs/routing).
- [Powerful dependency injection container](https://laravel.com/docs/container).
- Multiple back-ends for [session](https://laravel.com/docs/session) and [cache](https://laravel.com/docs/cache) storage.
- Expressive, intuitive [database ORM](https://laravel.com/docs/eloquent).
- Database agnostic [schema migrations](https://laravel.com/docs/migrations).
- [Robust background job processing](https://laravel.com/docs/queues).
- [Real-time event broadcasting](https://laravel.com/docs/broadcasting).

Laravel is accessible, powerful, and provides tools required for large, robust applications.

## Learning Laravel

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework.

You may also try the [Laravel Bootcamp](https://bootcamp.laravel.com), where you will be guided through building a modern Laravel application from scratch.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[WebReinvent](https://webreinvent.com/)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel/)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Jump24](https://jump24.co.uk)**
- **[Redberry](https://redberry.international/laravel/)**
- **[Active Logic](https://activelogic.com)**
- **[byte5](https://byte5.de)**
- **[OP.GG](https://op.gg)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
