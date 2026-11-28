# 0.9 revizyonu — sahibin istekleri (2026-11-28)

Bu belge sahibin tek mesajda verdiği istekleri ve uygulama kararlarını toplar. Ajanlar buna göre çalışır.

## A. Yang Borsası — yeni çalışma modeli (öneri; sahip revize edecek)

**Kur belirleme kaldırılır.** Yönetici artık server başına fiyat girmez. Fiyatlar satış emirlerinden (ilanlardan) otomatik hesaplanır.

| Kavram | Kural (varsayılan, yönetimden değiştirilebilir) |
|---|---|
| Referans fiyat (R) | O serverdaki **en ucuz 5 satış emrinin** birim fiyat ortalaması. 5'ten az emir varsa olanların ortalaması; hiç emir yoksa son bilinen R. |
| AL fiyatı (sitenin üyeye sattığı) | `R × 1,10` — alış ile satış arasında **%10 makas** |
| SAT tavanı (üyenin emir girebileceği en yüksek fiyat) | `R` (referansın üstünde emir girilemez; böylece fiyatlar şişmez) |
| Asgari kâr | Bir eşleşmede `(AL − satış emri fiyatı) / AL ≥ %3` olmalı. Değilse **eşleşme yapılmaz**, yöneticiye uyarı düşer. |

**Eşleşme otomatik ve anında olur** (alım emri girildiği anda ve yeni satış emri geldiğinde):
1. Önce siparişin **tamamını karşılayan en ucuz** satış emri aranır → tek eşleşme.
2. Yoksa en ucuz uygun emirlerden **parça parça** doldurulur (en fazla 3 emir; örn. 1000'lik alım 600 + 400 ile).
3. Karşılanamayan kalan miktar "kalan X bekliyor" olarak sırada durur; yeni uygun satış emri gelince otomatik eşleşir.
4. %3 kâr şartını sağlamayan emirle asla eşleşilmez. Hiçbir emir uygun değilse alım bekler ve yönetici **"Kârsız / eşleşemeyen alım"** uyarısı görür.

**Kullanıcı mağdur olmasın:**
- Alıcı, emir verdiği andaki AL fiyatını öder; fiyat sonradan değişse de etkilenmez.
- Eşleşmeyen kısım için alıcı istediği an iptal edip parasını geri alır (bugünkü kural).
- Satıcı, emrini girerken sıradaki **diğer satıcıların fiyatlarını** (kaydırmalı liste) ve kaçıncı sırada olacağını görür; satılınca kendi girdiği fiyat bakiyesine geçer.

**Operatör (yönetici) ekranı — adım adım, tek uzun sayfa değil:**
1. **Siparişi seç** (eşleşmiş, teslim bekleyen alımlar listesi)
2. **Bilgileri gör** (alıcı karakter adı/kanal, satıcının oyun hesabı bilgileri, miktar) — eşleşme otomatik yapıldığı için seçince hepsi görünür
3. **Teslim edildi** → satıcının bakiyesine geçer, alıcıya bildirim gider.

**Üye ekranı:**
- Kartlarda ok simgeleri yerine yazılı **AL** ve **SAT** butonları.
- Alım emri durumu sade: "Eşleşti — teslim ediliyor" / "Kısmen eşleşti — kalan X bekliyor" / "Tamamlandı". Ayrı "Sırada/Hazırlanıyor" adımları kaldırılır.
- SAT penceresindeki "Kuyruk sistemi" açılır alanında diğer satıcıların fiyatları kaydırmalı liste olarak görünür.

**Yönetim ayarları:** makas % (10), asgari kâr % (3), referans için emir sayısı (5), bir alımın en fazla bölüneceği emir sayısı (3), server aç/kapat ve birim. Fiyat girme alanları kaldırılır.

## B. Bildirim ve doğrulama politikası
- Giriş doğrulama kodu (WhatsApp/SMS/e-posta) **yalnızca yeni/farklı bir cihazdan** girişte istenir. Aynı cihaz kalıcı olarak güvenilir sayılır (çıkış yapsa da); şifre değişirse veya "tüm cihazlardan çık" denirse sıfırlanır.
- WhatsApp / SMS / e-posta bildirimleri **yalnızca siparişlerle ilgili** olaylar için kullanılır. Diğer olaylar sadece site içi bildirim.
- E-posta ayrıca **şifre yenileme bağlantısı** için kullanılır.
- **Üyelikte hoş geldin e-postası kaldırılır.**
- **SMS (NetGSM) sistemi geri eklenir**; WhatsApp ve e-posta ile birlikte üç kanal olur.
- **Mesaj şablonlarına WhatsApp ve SMS** de eklenir.

## C. e-Gider Pusulası
- Ayarlarda **e-Belge entegratörü seçilir** ve seçilen entegratörün **API bilgileri** (kullanıcı adı, şifre/anahtar, test/canlı, gerekiyorsa şube/etiket) aynı yerde girilir; "Bağlantıyı test et" çalışır.
- Pusulaya girmesi gereken tüm bilgiler orada toplanır.
- **Şirket bilgileri boş bırakılır** (şirket kurulunca doldurulacak); demo/örnek değerler silinir.

## D. Arayüz
- Üst satırda kaldırılan **mesaj (zarf) butonu geri gelir**; mobilde logo yazısı sığmazsa "yangpazar" yazması yeterli.
- **Aldıklarım:** onay sütunu ekrana sığmıyor → mobilde kart düzeni, yatay kaydırma yok.
- **Ana sayfa** düzeni toparlanır ve optimize edilir; reklam alanı boyutları düzgün oranlarda.
- **Site alt kısmı (footer)** itemci.com örneğindeki düzene benzer, yangpazar'a göre: Kurumsal (Gizlilik, Çerez, İade, Üyelik sözleşmesi, Mesafeli satış, KVKK, Hakkımızda, Reklam), Destek (SSS, Bize ulaşın), sosyal medya, ETBİS karekodu, ödeme logoları.
- **Ortaklık başvuruları** kartı bozuk (yazılar harf harf alt alta) → düzeltilir.
- **Para çekme** (üye ve yönetici) adım adım akış.
- **Tema:** "yapay zekâ yapmış" görünümünden çıkıp elle işlenmiş, özenli bir görünüm.
- Hepsi mobil ve masaüstünde düzgün.
