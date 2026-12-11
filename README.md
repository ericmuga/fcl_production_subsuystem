<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400"></a></p>

<p align="center">
<a href="https://travis-ci.org/laravel/framework"><img src="https://travis-ci.org/laravel/framework.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## Runtime and Laravel upgrade

This application uses Laravel 13, Tinker 3, and PHPUnit 12. The local WMS web workers use PHP 8.6; PHP 8.3–8.5 remain available for Composer operations. PHP 8.6 passes the application tests, but the installed `ezyang/htmlpurifier` dependency still excludes PHP 8.6 in its package metadata, so Composer platform checks on PHP 8.6 report that incompatibility. Resolve dependencies using PHP 8.3 until that package adds PHP 8.6 support.

On this Windows workstation, run Composer with PHP 8.3 and Artisan with PHP 8.6:

```powershell
& 'C:\php-8.3.6-nts-Win32-vs16-x64\php.exe' 'C:\ProgramData\ComposerSetup\bin\composer.phar' install
& 'C:\php-8.6.0-Win32-vs18-x64\php.exe' artisan --version
& 'C:\php-8.6.0-Win32-vs18-x64\php.exe' artisan serve
```

Configure IIS/Nginx and background workers to use a supported PHP version as well. After deploying the updated dependencies, clear configuration, route, and compiled view caches with `php artisan config:clear`, `php artisan route:clear`, and `php artisan view:clear`, then restart long-running workers using the normal service procedure. The upgrade retains the existing application structure and does not require database migrations.

The PHPUnit configuration defaults to an isolated in-memory SQLite database. These checks cover login rendering, forecast workbook conversion, and packing materials without requiring the application database:

```powershell
php vendor/phpunit/phpunit/phpunit tests/Unit tests/Feature/ExampleTest.php tests/Feature/DemandForecastConversionTest.php tests/Feature/SausagePackingMaterialsTest.php
```

The production-plan integration tests use `phpunit.integration.xml`, which reads the database connection from `.env` (or `.env.testing`, when present). Run this only against the migrated SQL Server test database with suitable fixtures; the tests insert and update records within rollback transactions:

```powershell
php vendor/phpunit/phpunit/phpunit -c phpunit.integration.xml
```

## WMS data refresh

Local SQL Server data refresh tooling is excluded from Git because it contains deployment-specific details. When installed, use its local README for configuration and progress commands. The source remains read-only.

## Demand forecast conversion

On Planned Orders, upload an `.xlsx` workbook containing the `Forecast By SKU` sheet and select the forecast week's Monday. The download has the ERP demand forecast headers and one row per listed SKU and day with a positive `Vol Pcs` value (Monday–Sunday). Quantities use `PC`; variant and base quantity are blank. Set the forecast name, location and component flag before downloading; no data is sent to BC. Recalculate and save formulas in Excel before uploading.

Before submission, the browser extracts the forecast sheet and its supporting Excel data into a smaller workbook; other sheets are not uploaded. The prepared workbook is limited to 1.5 MB to fit common PHP upload limits. The application also requires JavaScript and a browser that supports file uploads via `DataTransfer`. Rebuild the forecast script after changes with `npm run build-forecast-upload`.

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

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains over 1500 video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the Laravel [Patreon page](https://patreon.com/taylorotwell).

### Premium Partners

- **[Vehikl](https://vehikl.com/)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Cubet Techno Labs](https://cubettech.com)**
- **[Cyber-Duck](https://cyber-duck.co.uk)**
- **[Many](https://www.many.co.uk)**
- **[Webdock, Fast VPS Hosting](https://www.webdock.io/en)**
- **[DevSquad](https://devsquad.com)**
- **[Curotec](https://www.curotec.com/)**
- **[OP.GG](https://op.gg)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
