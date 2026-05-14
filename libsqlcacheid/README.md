# libsqlcacheid

Native implementation of `PCODE\M2Energetic\Provider\SqlCacheIdProvider` cache id normalization.

PHP-FPM should load the FFI scope during OPcache preload:

```ini
ffi.enable=preload
opcache.preload=/var/www/html/external-my-src/PCODE/M2Energetic/libsqlcacheid/preload.php
```

Build inside Warden from the module path loaded by PHP:

```sh
warden env exec php-fpm make -C external-my-src/PCODE/M2Energetic/libsqlcacheid
```

Verify PHP and C output:

```sh
warden env exec php-fpm make -C external-my-src/PCODE/M2Energetic/libsqlcacheid verify
```

The PHP provider uses the preloaded `PCODE_M2ENERGETIC_SQLCACHEID` FFI scope. The CLI verifier requires `preload.php` directly so it can run without restarting PHP-FPM.
