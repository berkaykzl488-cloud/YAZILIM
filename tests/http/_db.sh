# Ortak veritabanı ayarı (HTTP test paketleri). Kaynak olarak yüklenir:  . "$REPO/tests/http/_db.sh"   ($RUN tanımlı olmalı)
#
#   YP_TEST_DB=sqlite (varsayılan)  → $RUN/storage/test.sqlite (ya da önceden verilen YPT_SQLITE)
#   YP_TEST_DB=mysql                → her çalıştırmada YENİ bir yptest_<rastgele> veritabanı; çıkışta silinir (KEEP=1 ise kalır)
#        YP_TEST_MYSQL_HOST (127.0.0.1)  YP_TEST_MYSQL_PORT (3306)
#        YP_TEST_MYSQL_USER (yptest)     YP_TEST_MYSQL_PASS (yptest-local-pw)   ← yalnız yerel test sunucusu; canlı bilgi YAZMAYIN
#
# Sağlananlar:
#   DB_KUR=(…)            kurulum sihirbazının veritabanı alanları:   kur "$JAR" action=dbsave "${DB_KUR[@]}"
#   DB_SERVER_RX          bağlantı testinde görünen "Sunucu: <sürüm>" kalıbı
#   DB_PLAIN              storage/db.php'de düz metin olarak GÖRÜNMEMESİ gereken bir parça (SQLite yolu / MySQL şifresi)
#   sq "SQL" / sqx "SQL"  doğrulama sorgusu (SQLite lehçesiyle yazılır; MySQL'de tests/http/_sq.php çevirir)
#   db_has_table ad       yp_<ad> tablosu var mı
#   db_has_col tablo sütun
#   db_grep METİN         METİN veritabanında düz metin olarak geçiyor mu (şifreleme denetimleri)
#   db_snapshot [atla]    gerçek tabloların satır sayısı + içerik özeti (öz-sınama "gerçek tablolara dokunmaz" denetimi)
#   db_drop               MySQL test veritabanını siler (cleanup içinde çağrılır)
YPT_SQ="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)/_sq.php"
export YP_TEST_DB="${YP_TEST_DB:-sqlite}"
export YPT_DB="$YP_TEST_DB"
export YPT_SQLITE="${YPT_SQLITE:-$RUN/storage/test.sqlite}"
if [ "$YPT_DB" = mysql ]; then
  export YPT_MY_HOST="${YP_TEST_MYSQL_HOST:-127.0.0.1}" YPT_MY_PORT="${YP_TEST_MYSQL_PORT:-3306}"
  export YPT_MY_USER="${YP_TEST_MYSQL_USER:-yptest}" YPT_MY_PASS="${YP_TEST_MYSQL_PASS:-yptest-local-pw}"
  export YPT_MY_NAME="${YPT_MY_NAME:-yptest_$(date +%s)_$$_$RANDOM}"
  if ! php "$YPT_SQ" create; then echo "MySQL test veritabanı oluşturulamadı ($YPT_MY_USER@$YPT_MY_HOST:$YPT_MY_PORT)"; exit 1; fi
  DB_KUR=(driver=mysql "host=$YPT_MY_HOST" "port=$YPT_MY_PORT" "name=$YPT_MY_NAME" "user=$YPT_MY_USER" "pass=$YPT_MY_PASS" prefix=yp_)
  DB_SERVER_RX='Sunucu: [0-9]+\.[0-9]+'
  DB_PLAIN="$YPT_MY_PASS"
  echo "(veritabanı: MySQL/MariaDB $YPT_MY_NAME)"
else
  DB_KUR=(driver=sqlite "sqlite_path=$YPT_SQLITE")
  DB_SERVER_RX='Sunucu: 3\.'
  DB_PLAIN="test.sqlite"
fi
sq()  { php "$YPT_SQ" q "$1"; }
sqx() { php "$YPT_SQ" x "$1"; }
db_has_table() { [ -n "$(sq "SELECT name FROM sqlite_master WHERE name='yp_$1'")" ]; }
db_has_col()   { [ "$(sq "SELECT COUNT(*) FROM pragma_table_info('yp_$1') WHERE name='$2'")" = 1 ]; }
db_grep()      { php "$YPT_SQ" grep "$1"; }
db_snapshot()  { YPT_SNAP_SKIP="${1:-}" php "$YPT_SQ" snapshot; }   # gerçek tabloların satır sayısı + içerik özeti (JSON); $1: atlanacak tablolar (virgüllü)
db_drop()      { if [ "$YPT_DB" = mysql ] && [ "${KEEP:-0}" != 1 ]; then php "$YPT_SQ" drop; elif [ "$YPT_DB" = mysql ]; then echo "veritabanı: $YPT_MY_NAME"; fi; }
