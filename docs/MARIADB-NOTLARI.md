# MariaDB notları (P8a · 0.8.0)

Canlı site MariaDB 10.11 (sunucu varsayılan karakter seti **latin1**, katı `sql_mode`, tablo öneki `yp_`) üzerinde çalışır.
Bu sürüme kadar testlerin tamamı SQLite'ta koşuyordu. P8a'da tüm testler gerçek bir MariaDB 10.11'de (aynı ayarlarla) çalıştırıldı.

## Düzeltilen uyumsuzluklar

| Sorun (yalnız MariaDB/MySQL'de) | Belirti | Düzeltme |
|---|---|---|
| InnoDB'nin varsayılan yalıtımı REPEATABLE READ: kilitten (`FOR UPDATE`) **sonra** yapılan düz `SELECT`, işlemin kilitten **önce** alınmış anlık görüntüsünü okur | Aynı gün için kapasitesi 1 olan reklam alanına eşzamanlı iki rezervasyon geçti | `Db`: her bağlantıda `READ COMMITTED` (SQLite'taki `BEGIN IMMEDIATE` ile aynı sonuç). İkili günlük `STATEMENT` kipindeyse açılamaz; o zaman `Db::freshRead()` ile reklam doluluğu kilitli okunur |
| `Ledger::accountId`: hesabı aynı anda başka işlem açınca `INSERT IGNORE` atlanıyor, ardından düz `SELECT` satırı göremiyordu | "Hesap açılamadı: ESCROW:ADS" (500) | İkinci okuma `FOR UPDATE` (en son işlenmiş satır) |
| MySQL `UPDATE … SET a=…, b=<a'yı kullanan ifade>` atamalarını soldan sağa yapar; `b` artık `a`'nın **yeni** değerini görür (SQLite/standart SQL: eski değer) | Stoğu 2 olan ilandan 1 adet satılınca ilan "satıldı" oluyor, kalan stok satılamıyordu | `Orders::buy`: `status` ataması `stock`'tan önce. `tests/run.php` (`mysql-uyum`) uygulama SQL'inde bu kalıbı tarar |
| Yedek dökümü READ COMMITTED oturumda tutarlı anlık görüntü almaz | — (önlem) | `Backup::dump` kendi işlemini `REPEATABLE READ` + `WITH CONSISTENT SNAPSHOT` açar |

Ayrıca: tablo öneki sınırı 32 karaktere çıkarıldı (öz-sınamanın geçici öneki için), geri yükleme satır yazıcısı `Backup::load` olarak ayrıldı
(öz-sınama da aynı kodu kullanır), test sahteleri (`TestMock`, PayTR sahte token, `_test/outbox`) yalnız `YP_TEST=1` **ve** test
veritabanında (SQLite ya da adı `yptest` ile başlayan MySQL) açılır — canlı sitede değişiklik yok.

Denetlenip sorun bulunmayanlar: utf8mb4 (latin1 sunucuda da tüm tablolar `utf8mb4_unicode_ci`, bağlantı `SET NAMES utf8mb4`),
Türkçe karakter ve 4 baytlık emoji, `ON DUPLICATE KEY` / `INSERT IGNORE`, `LIMIT ?`, `SKIP LOCKED` (EP son kod), boşluksuz e-Gider
numarası, eşzamanlı satın alma/çekim, BIGINT kuruş ve ms zaman damgaları, ayrılmış sözcük sütunları, dizin uzunlukları (≤ 190),
0.2.0'dan 0.8.0'a sırayla yükseltme (veri korunur; yükseltilmiş şema taze kurulumla sütun sütun aynı), 50 MB'lık yedeğin 64 MB
bellek sınırında parça parça alınıp geri yüklenmesi.

## Canlı sitede öz-sınama

1. Siteye **yönetici** hesabıyla girin.
2. Aynı tarayıcıda `https://yangpazar.com/kurulum/selftest/` adresini açın.
3. Üstte ortam bilgisi görünür (PHP sürümü ve eklentileri, veritabanı sürümü, karakter setleri, `sql_mode`, işlem yalıtımı,
   yükleme/bellek/süre sınırları, cron'un son çalışması, HTTPS, tabloların utf8mb4 olup olmadığı). Kırmızı ✗ satırların altında ne
   yapılacağı yazar.
4. **Öz-sınamayı başlat**'a basın (10–30 sn). Adımlar: geçici tablolar → Türkçe/emoji → SQL davranışı → eşzamanlılık ve kilitler →
   yedek/silme/geri yükleme → temizlik.

Sınama gerçek tablolara **yazmaz**: tüm şema `yp_st<6 haneli kod>_` önekiyle kurulur, denenir ve sonunda silinir (yarıda kalırsa bir
sonraki başlatmada 1 saatten eski artıklar silinir). Sonuçlar `storage/log` günlüğüne de yazılır. Yalnız yönetici çalıştırabilir,
saatte en çok 6 kez. `✓` geçti, `✗` başarısız, `!` uyarı ya da atlandı (çalışmayı engellemez). Bir `✗` görürseniz ekran görüntüsünü
ve `storage/log` içindeki "Öz-sınama" satırlarını destekle paylaşın; o sırada yayına almayın.

## Geliştirici: testleri MariaDB'de çalıştırmak

```sh
YP_TEST_DB=mysql bash tests/http/p5.sh        # her çalıştırma yeni bir yptest_<rastgele> veritabanı açar, sonunda siler
YP_TEST_DB=mysql php tests/run.php
YP_TEST_DB=mysql bash tests/http/upgrade.sh   # 0.2.0 → … → güncel yükseltme zinciri + büyük yedek
YP_TEST_DB=mysql bash tests/http/selftest.sh
```

Bağlantı: `YP_TEST_MYSQL_HOST/PORT/USER/PASS` (varsayılanlar yalnız yerel test sunucusu içindir; `yptest%` veritabanlarında yetkili bir
kullanıcı gerekir). `YP_TEST_DB_ISOLATION=REPEATABLE-READ` ile READ COMMITTED açılamayan hosting durumu da denenebilir.
Varsayılan (`YP_TEST_DB` yok) SQLite'tır; eski komutlar değişmeden çalışır.
