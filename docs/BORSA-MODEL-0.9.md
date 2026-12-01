# Yang Borsası — yeni çalışma şekli (0.9)

Bu belge borsanın artık nasıl çalıştığını sade bir dille anlatır. Rakamların hepsi yönetim panelinden değiştirilebilir
(**Yönetim › Borsa › Fiyat ve ayarlar**).

## 1. Fiyatları artık siz girmiyorsunuz

Eskiden her server için "siteden satın al" fiyatını elle yazıyordunuz. Bu kalktı. Fiyat, üyelerin verdiği **satış emirlerinden**
kendiliğinden hesaplanır:

| Ad | Nasıl hesaplanır | Ayardaki varsayılan |
|---|---|---|
| **Referans fiyat (R)** | Satıştaki **en ucuz 5 emrin** birim fiyat ortalaması | 5 emir |
| **AL fiyatı** (üyenin sitemizden alırken ödediği) | R'nin **%10 fazlası** | makas %10 |
| **SAT tavanı** (üyenin siteye satarken yazabileceği en yüksek fiyat) | R'nin kendisi | — |
| **Asgari kâr** | Bir eşleşmede en az **%3** kâr kalmalı; kalmıyorsa o emirle eşleşilmez | %3 |

- 5'ten az emir varsa olanların ortalaması alınır.
- Satışta hiç emir kalmazsa **son bilinen fiyat** kullanılır (fiyat birden kaybolmaz).
- Bir server'da hiç emir olmamışsa kartta **"Fiyat oluşmadı"** yazar; o server'da AL kapalıdır, SAT açıktır. İlk emirler fiyatı belirler.

### Örnek

Satıştaki en ucuz 5 emir: **15,27 · 16,01 · 16,92 · 17,05 · 17,14 TL**

- R = (15,27 + 16,01 + 16,92 + 17,05 + 17,14) ÷ 5 = 82,39 ÷ 5 = **16,48 TL**
- AL fiyatı = 16,48 × 1,10 = **18,13 TL** (alıcı bunu öder)
- SAT tavanı = **16,48 TL** (yeni satış emri bundan pahalı olamaz)
- %3 kâr şartı: 18,13 ödeyen bir alıcı için satış emri en fazla **17,58 TL** olabilir.

Bu alıcı hangi emirle eşleşirse adet başına kârınız:

| Satış emri | Satıcıya giden | Kârınız (adet başı) | Kâr oranı |
|---|---|---|---|
| 15,27 | 15,27 | 2,86 | %15,8 |
| 16,01 | 16,01 | 2,12 | %11,7 |
| 16,92 | 16,92 | 1,21 | %6,7 |
| 17,05 | 17,05 | 1,08 | %6,0 |
| 17,14 | 17,14 | 0,99 | %5,5 |
| 17,90 olsaydı | — | **eşleşmez** (%1,3 < %3) | |

## 2. Eşleşme kendiliğinden ve hemen olur

Alıcı "Bakiyemle satın al" dediği anda sistem siparişi satış emirleriyle eşleştirir. Sizin "Eşle" demeniz gerekmez.
Kural sırası:

1. Siparişin **tamamını tek başına karşılayan en ucuz** satış emri varsa onunla eşleşir.
2. Yoksa sipariş **en fazla 3 emre** bölünür; tamamını karşılayan en ucuz birleşim seçilir.
3. O da mümkün değilse en ucuz emirlerden alınabildiği kadar alınır; **kalan kısım sırada bekler** ve yeni uygun satış emri
   gelince kendiliğinden eşleşir.
4. **%3 kâr bırakmayan emirle asla eşleşilmez.**
5. Üye kendi satış emrinden kendisi alamaz.

### 1000 adetlik örnek

Satışta şu emirler olsun: 300 adet × 15,27 · 300 adet × 16,01 · 300 adet × 16,92 · 800 adet × 17,05. Alıcı 1000 adet ister (AL 18,13).

- Tek başına 1000'i karşılayan emir yok (en büyüğü 800).
- 3 parçaya bölünür, en ucuz tamamlayan birleşim: **300 × 15,27 + 300 × 16,01 + 400 × 17,05**.
- Alıcı öder: 1000 × 18,13 = **18.130 TL**. Satıcılara: 4.581 + 4.803 + 6.820 = **16.204 TL**. Kârınız: **1.926 TL**.
- Satışta yalnız 300 + 300 olsaydı: 600 adet hemen eşleşir, **kalan 400 bekler**; yeni satış emri gelince otomatik eşleşir.

## 3. Uyarı: "Kârsız / eşleşemeyen alım"

Bir alımın bir kısmı ya da tamamı eşleşemiyorsa yönetimde uyarı görürsünüz (**Bugün** ekranında ve **Borsa › Siparişler**'de):

- **Satıcı yok**: o server'da satışta emir kalmamış. Yeni emir gelince kendiliğinden eşleşir.
- **Kârsız**: satıştaki emirler pahalı; eşleşirse %3'ten az kâr kalırdı, o yüzden eşleşmedi. Ekranda "bu alım için en fazla X TL
  olmalı" yazar. (Örnek: alıcı fiyat düşükken almış, sonra ucuz emirler bitmiş.)
- **Bölme sınırı**: sipariş zaten 3 emre bölünmüş; kalanı tek seferde karşılayan bir emir bekleniyor.

Ne yapabilirsiniz: bekleyebilir, **"Eşleşmeyi yeniden dene"** diyebilir ya da **"Kalanı iptal et ve iade"** ile alıcının parasını
geri verebilirsiniz. Para hiçbir zaman kaybolmaz: alıcının ödediği tutar teslim edilene kadar havuzda durur.

## 4. Operatör ekranı: 3 adım

**Yönetim › Borsa › Siparişler** artık tek uzun sayfa değil:

1. **Siparişi seç** — teslim edilecek alımlar kısa kartlar halinde (telefonda da rahat).
2. **Bilgiler** — alıcının karakter adı, teslim yeri; eşleşen satıcı(lar), oyun hesabı bilgileri (şifreler "Şifreleri göster" ile açılır
   ve kayda geçer), adet, fiyat, kârınız.
3. **Teslim edildi** — her parça için bir düğme. Basınca satıcının bakiyesine **kendi fiyatı × adet** geçer, alıcıya bildirim gider.
   Bütün parçalar teslim edilince sipariş tamamlanır.
   Satıcının hesabına girilemezse **"Teslim alınamadı"**: o satıcının emri kapatılır (ona haber gider), alımın kalanı başka emirlerle
   hemen yeniden eşleştirilir.

Alıcıyı çağırma, bilgi isteme ve siparişi iptal etme "Alıcıya haber ver · diğer işlemler" altında durur.
Kendi alımınızda ya da kendi satış emrinizin eşleştiği bir siparişte operatörlük yapamazsınız (başka bir yetkili yapmalı).

## 5. Üyeler ne görür

- Borsa kartlarında oklar yerine yazılı düğmeler: **AL** (siteden al, fiyat ve "Satışta N") ve **SAT** (siteye sat, "en fazla" fiyat ve
  sıra başı).
- **AL penceresi**: fiyat sabittir; "kaç adedin hemen eşleşeceği" yazar. Alıcı sipariş anındaki fiyatı öder, sonra fiyat değişse de
  etkilenmez. Pencere açıkken fiyat değişirse sistem ödeme almadan önce yeni fiyatı gösterir.
- **SAT penceresi**: "Kuyruk sistemi" açılınca diğer satıcıların fiyatları kaydırmalı bir listede görünür (sıra, fiyat, adet — isim yok)
  ve yeni emrin kaçıncı sıraya gireceği işaretlenir.
- **Bekleyen işlemlerim**: alım durumu sade — "Eşleşti — teslim ediliyor", "Kısmen eşleşti — kalan X bekliyor", "Tamamlandı".
  Eşleşmeyen kalan için **"Kalanı iptal et"** düğmesi vardır; tutar hemen bakiyeye döner.
- Satıcı: emri eşleşince bildirim alır; teslim edilince kendi fiyatı × adet bakiyesine geçer.

## 6. Değiştirebileceğiniz ayarlar

**Yönetim › Borsa › Fiyat ve ayarlar**:

- **Makas** (%10) — AL fiyatı R'nin yüzde kaç fazlası.
- **Asgari kâr** (%3) — bundan az kâr bırakan emirle eşleşilmez. Makastan küçük olmalı (makas %10 iken en fazla %9,09), yoksa tavandaki
  emirler hiç eşleşmez; sistem buna izin vermez.
- **Referans emir sayısı** (5) — R kaç ucuz emrin ortalaması.
- **Bölme hakkı** (3) — bir alım en fazla kaç emre bölünür.
- **Teslimat yeri**, server başına **açık/kapalı** ve **birim**.

Her server kartında canlı olarak R, AL fiyatı, SAT tavanı, açık emir sayısı ve uyarılar görünür. Ayarları kaydedince bekleyen alımlar
yeni ayarlarla yeniden denenir.

## 7. Karar vermeniz gerekebilecek konular

1. **Fiyat yalnız aşağı gidebilir mi?** SAT tavanı R olduğu için yeni emirler hep ortalamanın altında kalır; zamanla fiyat düşme
   eğiliminde olur. Oyunda yang değerlenirse satıcılar daha yüksek fiyat yazamaz. İsterseniz tavanı "R'nin %5 fazlası" gibi biraz
   esnek yapabiliriz.
2. **İlk fiyatı kim belirlesin?** Hiç emri olmayan bir server'da ilk satıcı istediği fiyatı yazabilir (şu anki kural). Çok yüksek
   yazarsa ilk alıcılar pahalı alır. İsterseniz yeni açılan server için bir "başlangıç fiyatı" girebileceğiniz alan ekleyebiliriz.
3. **Bölme sınırı dolunca**: sipariş 3 emre bölündükten sonra kalan kısım yalnız **tamamını tek seferde karşılayan** bir emirle
   eşleşir (alıcı mağdur olmasın diye bu tamamlayıcı 4. parçaya izin verdik). İsterseniz bunu kapatıp kesin 3 parça yapabiliriz;
   o zaman kalan kısmı alıcı iptal eder ya da siz iade edersiniz.
