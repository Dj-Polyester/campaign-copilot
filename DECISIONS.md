# Teknik Kararlar

Projenin mevcut ölçeğinde performans belirleyici bir seçim kriteri değildir. Projeyi daha da karmaşıklaştırmamak adına event streaming mekanizmaları (Örneğin Kafka) tercih edilmemiştir. 

## Uygulanan teknoloji kararları

### 2.1. Vue 3

Arayüz yerel Vue 3 tarayıcı modülünü kullanır. Statik dosyaları PHP ile aynı origin üzerinden sunmak kurulumdan ayrı Node servisini ve CDN bağımlılığını kaldırır. Sunucu yalnız API ve izin verilen statik dosyaları sunar.

### 2.2. PHP ve PDO

Web API ve worker aynı segment derleyicisini ve teslimat kodunu kullanır. Kuyruk işlemleri PostgreSQL transaction’ları ve satır kilitleriyle yürür. Laravel ilk tasarımda değerlendirildi; uygulanan sürüm düz PHP’dir.

### 2.3. PostgreSQL

SQLite'ın en önemli avantajı ayrı bir veritabanı sunucusu gerektirmemesidir. Veriler tek bir dosyada saklanır. Ancak SQLite aynı anda yalnızca bir yazma işleminin gerçekleştirilmesine izin verir. MySQL benzer özellikler sunan güçlü bir ilişkisel veritabanı alternatifidir. Daha aşina olduğum için PostgreSQL tercih ettim  MongoDB esnek doküman yapısı ve kolay veri modelleme avantajları sunmaktadır ama veri şemamız belli olduğu için ve gönderim kuyruğunu aynı transaction içinde yönetebildiğimiz için PostgreSQL daha avantajlı.

### 2.4. PostgreSQL tabanlı kuyruk

PostgreSQL tercihinde worker'ların polling ile görev sorgulaması ve kuyruk işlemlerinin veritabanına getireceği ek yük kabul edilmiştir. PostgreSQL'i halihazırda veritabanı olarak kullandığımız ve işlerin durumunu transaction içinde saklayabildiğimiz için ayrı bir kuyruk servisine ihtiyaç duymadık. Ayrıca kampanya onayı ve gönderim görevlerinin aynı transaction içerisinde kaydedilebilmesi veri tutarlılığı açısından avantaj sağlamaktadır. Aşağıda alternatiflerin avantajları ve neden tercih edilmediklerini belirttim.

Redis: Bellek ağırlıklı çalışması düşük gecikmeli kuyruk işlemleri sağlar. Blocking Pull mekanizması sayesinde worker'ların sürekli sorgulama yapma (polling) ihtiyacını azaltabilir. Ancak ek servis ve veri kalıcılığı yönetimi gerektirir.

RabbitMQ: Mesaj yönlendirme, ACK/NACK, prefetch ve Push tabanlı görev teslimi gibi gelişmiş mesajlaşma mekanizmaları sunar. Ancak projemizde bu seviyede gelişmiş mesaj yönlendirme ihtiyacı bulunmamaktadır. Ayrıca ek broker servisi ve entegrasyon gerektirir.

### 2.5. Claude API

Web servisi brief’i ve yerel segment şemasını Claude’a gönderir. Messages API’deki `propose_campaign` aracı, segment, konu ve mesajı tek öneride döndürür. Backend bu öneriyi doğruladıktan sonra kullanıcıya sunar. MockLLM yalnızca test dizininde bulunur. SMS ve e-posta sağlayıcısı her ortamda mock olarak çalışır.

### 2.6. REST API + SSE

REST API'da client bir istek gönderir, backend işlemi gerçekleştirir, cevap döndürür ve isteği tamamlar. SSE'de ise client sunucuya bir HTTP isteği gönderir. Sunucu cevabı tamamlayıp kapatmak yerine bağlantıyı açık tutar ve yeni veriler gönderir. Kampanya oluşturma, düzenleme ve onay için REST yeterlidir. Mesaj akışı ve dashboard güncellemeleri ağırlıklı olarak sunucudan tarayıcıya akar ve bu işlemler bağlantı kapatılmadan yürütüldüğü için SSE uygundur, yani HTTP polling yapmıyoruz. Uygulamada sürekli çift yönlü iletişim gereksinimi bulunmadığından WebSocket tercih edilmemiştir.

### 2.7. Docker Compose + Makefile

Docker Compose ve make test case gereksinimleridir.

### 2.8. Kampanya segmentleri için JSON sorgu dili

Case gereği, doğal dille verilen kampanya tanımından üretilen sorgunun JSON biçiminde olması gerekiyor. Amacım, az sayıda terimi bir araya getirerek karmaşık kampanya koşullarını ifade edebilen, okunması ve hata ayıklaması kolay bir sorgu dili tasarlamaktı. JSON’un yapısını tasarlarken SQL sözdizimine olabildiğince sadık kaldım. Örneğin bir alt sorgunun `select`, `from` ve `where` bölümleri JSON’da da açıkça görülüyor. Böylece beklenmedik bir sonuç aldığımda Claude’un ürettiği JSON ile PostgreSQL’de çalıştırılan SQL’i yan yana okuyup hatanın hangi koşuldan kaynaklandığını izleyebiliyorum.

Bu sorgu dilini kampanyanın hedeflediği kullanıcıları bulmak için tasarladım. Bu yüzden her dış sorgunun temeli `SELECT users.id, users.first_name, users.last_name, users.phone, users.email, users.sms_consent, users.email_consent FROM users`. Kampanyaya göre değişen kısım, hangi kullanıcıların bu sonuca gireceği. Örneğin satın alma koşulunu değerlendirirken olay ve ürün tablolarına başvurabiliyorum. Sonuçta yine koşulu sağlayan kullanıcıların kimliklerini, adlarını, soyadlarını, telefon numaralarını, e-posta adreslerini ve her kanal için izin durumunu döndürüyorum.

Her yeni kampanya senaryosu için ayrı bir filtre tanımlamak yerine, ilişkisel cebirdeki seçim, izdüşüm ve birleştirme işlemlerini temel aldım. Bunlara sayma, metin eşleme ve sıralamayı ekledim. Aşağıdaki **14 terim**, sabit kullanıcı çıktısı üzerinde segmenti tanımlamak için kullandığım işlemler. Bu sayımda her karşılaştırma operatörünü ayrı ele aldım. JSON’da `on` birleştirme koşulunu, `query` alt sorguyu, `column`, `op` ve `value` ise karşılaştırmanın parçalarını gösteriyor.

| Terim | Görevi |
|---|---|
| `where` | Bir satırın sonuca girmesi için sağlaması gereken koşulu belirtir. |
| `join` | Örneğin bir kullanıcı olayını ilgili ürüne bağlar. Eşleşme kuralı `on` içinde yazılır. |
| `=` | İki değerin eşitliğini sınar. |
| `<` | Soldaki değerin sağdakinden küçük olup olmadığını sınar. |
| `>` | Soldaki değerin sağdakinden büyük olup olmadığını sınar. |
| `ilike` | Metni büyük/küçük harf ayrımı gözetmeden bir desenle eşleştirir. |
| `and` | Alt koşulların tümünün sağlanmasını ister. |
| `or` | Alt koşullardan en az birinin sağlanmasını ister. |
| `not` | Bir koşulun mantıksal tersini alır. |
| `as` | İç sorgunun seçtiği sütuna veya sayım sonucuna ad verir. İç sorgunun sıralamasında bu ad kullanılabilir. Dış sorgudaki yedi çıktı adı sabittir. |
| `count` | Kaynağındaki satırları sayar. `from` içinde başka bir sorgu verildiğinde o sorgunun sıralama, tekilleştirme ve limit sonrası ürettiği satırları sayar. |
| `distinct` | Sonuçtaki yinelenen satırları tekilleştirir. Sayım içinde kullanıldığında seçilen sütunun birbirinden farklı ve NULL olmayan değerlerini sayar. |
| `order` | Sonucu verilen sütunlara göre artan veya azalan sıraya dizer. |
| `limit` | Sıralanmış sonuçtan en fazla kaç satır döneceğini belirler. |

### SQL ve model yanıtı örneği

İstanbul’da yaşayan ve en az üç farklı ürünü satın almış kullanıcılar için sabit yedi alan döner. İç sorgu yalnız ilgili kullanıcının satın alma olaylarını sayar.

```sql
SELECT users.id, users.first_name, users.last_name, users.phone, users.email,
       users.sms_consent, users.email_consent
FROM users
WHERE users.city = 'İstanbul'
  AND (SELECT COUNT(DISTINCT user_events.product_id)
       FROM user_events
       WHERE user_events.user_id = users.id
         AND user_events.event_type = 'purchase_completed') > 2;
```

Aynı segmenti taşıyan tam model yanıtı:

```json
{
  "segment": {
    "select": [
      "users.id",
      "users.first_name",
      "users.last_name",
      "users.phone",
      "users.email",
      "users.sms_consent",
      "users.email_consent"
    ],
    "from": "users",
    "where": {
      "and": [
        {
          "column": "users.city",
          "op": "=",
          "value": "İstanbul"
        },
        {
          "column": {
            "query": {
              "select": [
                {
                  "count": {
                    "distinct": "user_events.product_id"
                  }
                }
              ],
              "from": "user_events",
              "where": {
                "and": [
                  {
                    "column": "user_events.user_id",
                    "op": "=",
                    "value": {
                      "column": "users.id"
                    }
                  },
                  {
                    "column": "user_events.event_type",
                    "op": "=",
                    "value": "purchase_completed"
                  }
                ]
              }
            }
          },
          "op": ">",
          "value": 2
        }
      ]
    }
  },
  "subject": "Favorilerine yeni seçenekler",
  "message": "Merhaba {{first_name}}, yeni sezon ürünlerimizi keşfet!"
}
```

### 2.9. Teslimatın yeniden denenmesi

Mock sağlayıcının geçici hatalarında beklemeyi her seferinde iki katına çıkarmak arka arkaya istek göndermeyi önler. Worker her yeniden denemede aynı iş kimliğini kullanır. Başarılı mock teslimat kaydı ve işin tamamlanması aynı veritabanı işlemi içinde kaydedilir. Bu yüzden worker işlem tamamlanmadan kapanırsa ikisi birlikte geri alınır.

## Case gereksinimleri ve uygulamadaki karşılıkları

Case’in iş bağlamındaki günlük milyonlarca alıcı, müşterilerin gönderim hacmini anlatır. Bu proje için ölçülen sınır, kanal başına gönderim denemeleri arasındaki süredir. Günlük milyonlarca teslimat için uçtan uca yük testi yapılmadı.

**Test yerleri.** Tablodaki kısa adlar aşağıdaki çalıştırılabilir dosyaları gösterir.

- **HTTP** — [web-flow.php](backend/tests/web-flow.php)
- **Sözleşme** — [case-contract.php](backend/tests/case-contract.php)
- **Rastgele** — [random-delivery.php](backend/tests/random-delivery.php)
- **Tarayıcı** — [studio.py](tests/studio.py), `make test-browser`
- **Kurulum** — [compose.sh](tests/compose.sh), `make test-compose`
- **Teslim** — [handoff.sh](tests/handoff.sh), `make test-handoff`

| Gereksinim | Durum | Uygulama ve doğrulama | Test yeri ve kontrol | Testteki ifade şekli |
|---|---|---|---|---|
| Pazarlamacı brief yazar, model segment ve mesaj önerir | Uygulandı, otomatik testte mock kullanılır | `frontend/index.html` ve `frontend/app.js` brief’i gönderir. `backend/ClaudeClient.php` brief’i Claude Messages API’ye gönderir. | Tarayıcı: varsayılan brief ve üretilen üç düzenleme alanı. HTTP: tanınmayan brief için 422. | `Tarayıcı`, `Web akışı` |
| Örnek brief ile uçtan uca demo | Uygulandı, otomatik testte mock kullanılır | `frontend/app.js` içindeki ilk örnek İstanbul, 30 gün ve %30 indirim içerir. `MockLLM::generate` zaman aralığında sepete ekleme sayısını sıfırdan büyük, satın alma sayısını sıfıra eşit tutar. `web-flow.php` HTTP akışını Ankara brief’iyle sınar. | Sözleşme: güncel sepet, eski sepet, satın alma ve başka şehir örneklerinden yalnız beklenen kullanıcı seçilir. Tarayıcı: aynı brief onaya ve teslime gider. | `Kampanya sözleşmesi`, `Tarayıcı` |
| Gönderimden önce kitle büyüklüğü gösterilir | Karşılandı | `backend/web.php::audience` eşleşen, ulaşılabilir tekil kişi ve izinli kanal sayılarını hesaplar. `frontend/index.html` kitle panelinde gösterir. | HTTP: Ankara için eşleşen ve ulaşılabilir kişi sayısı ikidir. Tarayıcı: kitle sayısı onaydan önce görünür. | `Web akışı`, `Tarayıcı` |
| AI çıktısı yapılandırılmış JSON olur | Karşılandı | `backend/claude-response.schema.json` yalnız segment, subject ve message kabul eder. `backend/ResponseSchema.php` hem web hem CLI girişinde çalışır. | Sözleşme: geçerli yanıt kabul edilir, eksik konu, fazladan alan ve ham SQL içeren segment reddedilir. | `Kampanya sözleşmesi`, `Claude istemcisi` |
| Segment doğrulanır, modelin ham SQL’i çalıştırılmaz | Karşılandı | `backend/segment-query.schema.json`, `backend/SelectQuery.php::compileSelect` ve PostgreSQL EXPLAIN. Geçerli/geçersiz örnekler `backend/tests/segment-postgres.php` içinde. | `backend/tests/segment-postgres.php::checkPostgresSegments` şema ve plan hatalarını sınar. Rastgele: SQL satır ve sütunları bağımsız sonuçla karşılaştırılır. | `Segment sorguları`, `Rastgele gönderimler` |
| İçerik SMS ve email önizlemesine akarak gelir | Uygulandı, otomatik testte mock kullanılır | `POST /api/drafts` kitleyi, ardından doğrulanmış içerik parçalarını SSE ile gönderir. `frontend/app.js::consumeEvents` parçaları birleştirir. Üç alanlı sözleşmedeki message ilk SMS ve email gövdesini besler; onayda ikisi ayrı düzenlenebilir. | HTTP: birden fazla içerik olayı gelir. Tarayıcı: SMS, üretim sürerken görünür, SMS ve e-posta alanları sonunda beklenen indirimi içerir. | `Web akışı`, `Tarayıcı` |
| İnsan önizler, düzenler, onaylar | Karşılandı | `frontend/index.html` kişiselleştirilmiş örneği ve düzenleme alanlarını sunar. `backend/web.php` taslağı kaydeder; onay endpoint’i kuyruğu oluşturur. `backend/tests/web-flow.php` onay öncesi sıfır işi ve düzenlenen metinleri kontrol eder. | Tarayıcı: SMS düzenlenir, kişiselleştirilmiş önizleme açılır ve onaylanır. HTTP: onaydan önce iş yoktur, düzenlenen metinler teslim edilir. | `Tarayıcı`, `Web akışı` |
| Kanal izni olmayan kullanıcıya mesaj gitmez | Karşılandı | `Delivery.php::enqueue` izin ve adresi filtreler; `processOne` gönderim öncesi tekrar kontrol eder. `backend/tests/random-delivery.php` izin/adres değişimini test eder. | Rastgele: `unique consented jobs` ve sağlayıcı makbuzları, bağımsız izin/adres hesabıyla karşılaştırılır. Seçili vakalarda onaydan sonra SMS izni veya e-posta adresi kaldırılır. | `Rastgele gönderimler` |
| SMS en fazla 160, email konusu en fazla 80 karakter | Karşılandı | Arayüz şablon uzunluğunu gösterir. `database/init/03-delivery.sql` kişiselleştirilmiş metinde char_length uygular; ihlalde onay geri alınır. HTTP testinde uzun SMS reddedilir. | HTTP: 161 karakter SMS ve 81 karakter Unicode konu 422 alır. Rastgele: kişiselleştirme sonrası limit sonucu bağımsız hesaplanır. | `Web akışı`, `Rastgele gönderimler` |
| Kişiselleştirme değişkenleri | Karşılandı | `backend/Delivery.php` konu ve gövdelerde {{first_name}} ve {{last_name}} alanlarını açar. `frontend/app.js::personalize` önizleme sunar. | HTTP: mock gelen kutusunda “SMS Bora” ve “E-posta Ay” aranır. Tarayıcı: “Merhaba Deniz!” önizlemesi doğrulanır. | `Web akışı`, `Tarayıcı` |
| Asenkron gönderim | Karşılandı | `delivery.jobs`, `backend/send.php worker` ve `compose.yaml` içindeki bağımsız worker. | Rastgele: `receipts before worker` sıfır olmalıdır. Tarayıcı: durdurulmuş worker ile işler bekler, worker başlayınca teslimat tamamlanır. | `Rastgele gönderimler`, `Tarayıcı` |
| Kanal başına saniyede en fazla 100 mesaj | Karşılandı | `Delivery.php::processOne` kanal saat satırını kilitler; denemeleri en az 10 ms aralıklı başlatır. Retry aynı saatten geçer. Rastgele test aralığı kontrol eder; paralel yük kapasitesi ölçülmedi. | Rastgele: `attempts before channel rate limit elapsed` her kanal için sıfır olmalıdır. Bu bir deneme aralığı kontrolüdür. | `Rastgele gönderimler` |
| Aynı mesaj aynı kişiye iki kez gitmez | Kampanya ve kanal başına karşılandı | Kullanıcı-kanal işi ve mock teslim kaydı benzersizdir. Aynı taslağa tekrarlı onay satır kilidiyle aynı kampanya kimliğini döndürür. `03-delivery.sql`, `04-drafts.sql`, `web.php`, `web-flow.php`. | HTTP: aynı taslağa ikinci onay aynı kampanya kimliğini ve toplam iki işi verir. Rastgele: iş sayısı ile alıcı/kanal makbuzları eşleşir. | `Web akışı`, `Rastgele gönderimler` |
| Retry stratejisi | Karşılandı | `Delivery.php::processOne` 429 ve 5xx sonuçlarında 1, 2, 4 saniye bekler; dört denemeden sonra işi failed yapar. | Sözleşme: sırayla 429 ve 503 döner. 1, 2, 4 saniyelik yeniden deneme zamanları, erken çalıştırmanın reddi ve dördüncü hatadan sonra işin kapanması kontrol edilir. | `Kampanya sözleşmesi`, `Rastgele gönderimler` |
| Mock SMS/email provider; hata, gecikme, 429; gerçek gönderim yok | Karşılandı | `Delivery.php::MockProvider` 429, 503, 50 ms gecikme ve başarılı teslimat davranışlarını uygular. Başarıda yalnız `delivery.mock_inbox` tablosuna yazar. | Sözleşme: 429 ve 503 makbuz üretmez, gecikmeli başarı en az 50 ms sürer ve mock gelen kutusuna yazılır. | `Kampanya sözleşmesi` |
| Canlı dashboard | Karşılandı | `GET /api/campaigns/{id}/events` durumları SSE ile taşır. Vue ekranı kanal bazında bekleyen, teslim, atlanan ve hatalı iş sayılarını gösterir. Alıcı tablosu `GET /api/campaigns/{id}/jobs` üzerinden yalnız başarılı teslimatları listeler. | Tarayıcı: işçi dururken bekleyen sayı görünür, işçi başlayınca aynı sayfa tamamlandı durumuna geçer. HTTP: SSE son durumu ve yalnız teslim edilen alıcılar doğrulanır. | `Tarayıcı`, `Web akışı` |
| Metrics ve health endpoint’leri | Karşılandı | `GET /api/metrics` kanal/durum bazında iş ve deneme sayısı döndürür. `GET /api/health` DB ve gerekli tablolara erişimi kontrol eder. Web ve PostgreSQL Compose sağlık kontrolleri mevcuttur. | HTTP: health yanıtında durum, model ve sağlayıcı doğrulanır. Metrics için iki kanalın durum, iş ve deneme sayıları karşılaştırılır. | `Web akışı` |
| API key olmadan mock LLM ile test | Karşılandı | `backend/tests/web-flow.php` test giriş noktasındaki MockLLM’i HTTP üzerinden çağırır. `RandomCampaignResponses.php` ayrıca bozuk ve geçerli yanıtlar üretir. | HTTP: süreçte `ANTHROPIC_API_KEY` boşken taslak üretimi ve onay başarılıdır.  [Claude brief testi](backend/tests/claude-briefs.php) [sonuç dosyasındaki](backend/tests/output/claude-results.json) sekiz kaydın başarı durumunu API çağrısı yapmadan raporlar. | `Web akışı`, `Claude brief` |
| Repoda örnek ortam dosyası | Çalışma kopyasında mevcut | Kök dizindeki `.env.example` boş `ANTHROPIC_API_KEY` ile yerel `APP_PORT` ayarını içerir. | `tests/project-files.sh`: örnek ortam dosyasında anahtarın boş tanımı bulunmalıdır. | `Proje dosyaları` |
| Gerçek Claude çağrısında anahtarı `.env` üzerinden okuma | Uygulandı | Compose, anahtar, model, Messages adresi, API sürümü, token sınırı ve zaman aşımını ortamdan web servisine aktarır. Stüdyo ve örnek kaydı aynı ayarları kullanır. `ClaudeClient` her istekte bunu `x-api-key` başlığına yazar. | [İstemci sözleşmesi](backend/tests/claude-client.php) yerel HTTP sunucusunda başlığı, model seçimini ve hata yollarını doğrular. Canlı kabul için kullanıcı anahtarı gerekir. | `Claude istemcisi` |
| Birkaç bin sahte kullanıcı, iletişim/izin ve alışveriş geçmişi | Karşılandı | `database/init/02-seed.sql` 5.000 kullanıcı, 100 ürün ve 10.000 olay üretir. `database/tests/test-db.sql` seed’i kontrol eder. | `database/tests/test-db.sql`: tablo büyüklükleri, olay zincirleri ve şehir başına kanal izinleri. Kurulum: reset sonrasında 5.000 kullanıcı ve 100 kampanya. | `Veritabanı`, `Compose` |
| Vue.js frontend ve Go/PHP backend | Karşılandı | `frontend/` Vue 3, `backend/` PHP 8.4 ve PDO. | Tarayıcı: yerel Vue uygulaması açılır ve PHP HTTP API üzerinden kampanya tamamlanır. | `Tarayıcı` |
| docker compose up ile kurulum, seed ve mock provider | Karşılandı | `compose.yaml` web, PostgreSQL ve worker’ı başlatır. Boş veri biriminde init SQL dosyaları çalışır. | Kurulum: temiz Compose projesi ayağa kalkar, reset çalışır ve üç servis çalışır durumdadır. Tarayıcı: Compose worker gerçek mock teslimat üretir. | `Compose`, `Tarayıcı` |
| make test | Karşılandı | `Makefile` veritabanı, segment, rastgele teslimat ve HTTP akışı testlerini geçici veritabanında çalıştırır. | `make test`: veritabanı, rastgele ve sabit vakalar, HTTP, temiz kurulum, tarayıcı, dosya envanteri ve teslim kontrolleri çalıştırılır. [Claude brief testi](backend/tests/claude-briefs.php) Git kapsamındaki [claude-results.json](backend/tests/output/claude-results.json) içindeki `passed` değerlerinden geçen/toplam örnek sayısını yazdırır. [Kayıt betiği](backend/tests/record-claude-briefs.php) bu değerleri üretirken brief’leri uygulamanın `POST /api/drafts` ucuna gönderir, API kabulünü, beklenen kitleyi ve kanal limitlerini denetler. Çıktı klasöründeki diğer dosyalar yereldir. | `Toplam` |
| README ve teknik kararlar | Karşılandı | `README.md` kurulum, endpoint’ler, mimari ve testleri; bu belge tercihleri ve kapsamı açıklar. | `tests/project-files.sh`: kurulum/test komutları, bu tablo ve mevcut proje dosyalarının README bağlantıları doğrulanır. Kararların gerekçeleri belge incelemesiyle değerlendirilir. | `Proje dosyaları` |
| GitHub/GitLab deposu | Yerel Git var; dış teslim doğrulanmadı | Çalışma ağacında Git deposu var. İnceleme sırasında yapılandırılmış uzak depo bulunmadı. | Teslim: güncel commit için GitHub/GitLab uzak dalı aranır. Uzak depo tanımlanana kadar kontrol başarısızdır. | `Teslim` |
| ai-sessions/ içinde gerçek Claude session export’ları | Adres edilmiyor | MockLLM oturumları Claude export’u üretmez. Teslim edilebilecek gerçek bir Claude oturumu sağlanmadı. | Teslim: `ai-sessions/` altında boş olmayan bir oturum dosyası aranır. Dosya gelince gerçek Claude çıktısı olduğu ayrıca incelenir. | `Teslim` |

**Canlı kabul.** README’deki adımlarla API anahtarını tanımlayın ve web servisini yeniden oluşturun. Stüdyoda bir taslak üretin, segment ile içerik önizlemesini inceleyin ve ilgili isteğin Claude Console kullanım kayıtlarında göründüğünü doğrulayın.
