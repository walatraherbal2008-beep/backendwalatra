<p align="center"><a href="https://laravel.com" target="_blank"><img src="https://raw.githubusercontent.com/laravel/art/master/logo-lockup/5%20SVG/2%20CMYK/1%20Full%20Color/laravel-logolockup-cmyk-red.svg" width="400" alt="Laravel Logo"></a></p>

<p align="center">
<a href="https://github.com/laravel/framework/actions"><img src="https://github.com/laravel/framework/workflows/tests/badge.svg" alt="Build Status"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/dt/laravel/framework" alt="Total Downloads"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/v/laravel/framework" alt="Latest Stable Version"></a>
<a href="https://packagist.org/packages/laravel/framework"><img src="https://img.shields.io/packagist/l/laravel/framework" alt="License"></a>
</p>

## About Laravel

Sinkronisasi master produk Walatra, preview penggantian katalog pengujian, dan pemeriksaan stok seluruh gudang dijelaskan di [panduan katalog eksternal](docs/api/external-product-catalog.md).

Panduan operasional server tersedia di [docs/deployment/sysadmin-first-run.md](docs/deployment/sysadmin-first-run.md).

Dokumentasi endpoint publik produk, bundle, kategori, pencarian, dan filter tersedia di [API katalog produk](docs/api/product-catalog.md).

Dokumentasi API simulasi order, dari login OTP sampai checkout tanpa Midtrans, tersedia di [docs/api/order-simulation.md](docs/api/order-simulation.md).

Untuk operasional production dengan pembayaran yang diverifikasi admin, ikuti [panduan order manual](docs/api/manual-orders.md).

Pembayaran order melalui Virtual Account dan QRIS tersedia di [API Midtrans Core](docs/api/midtrans-core-payments.md), termasuk Payment Notification URL, worker, dan [koleksi Postman](docs/postman/midtrans-core-payments.postman_collection.json). Hasil pengujian sandbox tersedia di [laporan verifikasi](docs/audits/2026-11-09-midtrans-core/README.md).

Panduan frontend dari tambah produk/bundle ke cart hingga checkout bertoken tersedia di [alur API cart dan checkout](docs/api/cart-checkout.md).
Dokumentasi khusus preview, pembuatan order, dan permintaan VA/QRIS tersedia di [API Checkout Order](docs/api/checkout-orders.md) serta [versi PDF](docs/api/checkout-orders.pdf).
Panduan khusus endpoint manajemen cart untuk frontend web dan Android tersedia di [API manajemen cart](docs/api/cart-management.md).

Pengelolaan alamat penerima, alamat utama, dan pemilihan alamat checkout tersedia di [API alamat customer dan lokasi Everpro](docs/api/customer-addresses.md).

Penetapan gudang produk untuk seluruh toko dikelola superadmin melalui [panduan pengaturan gudang](docs/warehouse-management.md).

Pengecekan stok per kode produk, sinkronisasi master gudang, dan pemilihan gudang terdekat berdasarkan koordinat alamat tersedia di [API stok dan gudang terdekat](docs/api/nearest-warehouse-stock.md).

Monitoring seluruh sumber order, subtotal toko, tindakan pembayaran, dan pembaruan otomatis tersedia pada [panduan Pesanan](docs/store-transactions.md).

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

Laravel has the most extensive and thorough [documentation](https://laravel.com/docs) and video tutorial library of all modern web application frameworks, making it a breeze to get started with the framework. You can also check out [Laravel Learn](https://laravel.com/learn), where you will be guided through building a modern Laravel application.

If you don't feel like reading, [Laracasts](https://laracasts.com) can help. Laracasts contains thousands of video tutorials on a range of topics including Laravel, modern PHP, unit testing, and JavaScript. Boost your skills by digging into our comprehensive video library.

## Laravel Sponsors

We would like to extend our thanks to the following sponsors for funding Laravel development. If you are interested in becoming a sponsor, please visit the [Laravel Partners program](https://partners.laravel.com).

### Premium Partners

- **[Vehikl](https://vehikl.com)**
- **[Tighten Co.](https://tighten.co)**
- **[Kirschbaum Development Group](https://kirschbaumdevelopment.com)**
- **[64 Robots](https://64robots.com)**
- **[Curotec](https://www.curotec.com/services/technologies/laravel)**
- **[DevSquad](https://devsquad.com/hire-laravel-developers)**
- **[Redberry](https://redberry.international/laravel-development)**
- **[Active Logic](https://activelogic.com)**

## Contributing

Thank you for considering contributing to the Laravel framework! The contribution guide can be found in the [Laravel documentation](https://laravel.com/docs/contributions).

## Code of Conduct

In order to ensure that the Laravel community is welcoming to all, please review and abide by the [Code of Conduct](https://laravel.com/docs/contributions#code-of-conduct).

## Security Vulnerabilities

If you discover a security vulnerability within Laravel, please send an e-mail to Taylor Otwell via [taylor@laravel.com](mailto:taylor@laravel.com). All security vulnerabilities will be promptly addressed.

## License

The Laravel framework is open-sourced software licensed under the [MIT license](https://opensource.org/licenses/MIT).
