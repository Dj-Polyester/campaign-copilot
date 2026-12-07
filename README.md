# Insider One · Kampanya Stüdyosu

Pazarlamacı brief girer, kitleyi ve kanal izinlerini görür, SMS ve e-postayı düzenleyip onaylar. Taslağı Anthropic Messages API üzerinden Claude üretir. SMS ve e-posta teslimatını yerel mock sağlayıcı yürütür. Gerçek kişilere mesaj gönderilmez.

## Çalıştırma

Uygulamayı Docker Compose ile proje kökünden başlatın. Make, test komutları için gereklidir.

1. [Claude Console API keys](https://platform.claude.com/settings/keys) sayfasında oturum açın. **Create key** ile çalışma alanınız için bir anahtar oluşturup kopyalayın. Console’daki **Billing** bölümünde API kullanım bakiyesini kontrol edin.
2. İlk kurulumda proje kökünde `test -f .env || cp .env.example .env` çalıştırın. Yerel `.env` içindeki `ANTHROPIC_API_KEY=` satırına anahtarı yazın. Bu dosya Git tarafından yok sayılır. Stüdyo ve brief kaydı aynı `ANTHROPIC_MODEL` değerini kullanır. Messages adresi, API sürümü, yanıt token sınırı ve zaman aşımı da `.env.example` içindeki `ANTHROPIC_*` ayarlarında gösterilir.
3. İlk açılış için aşağıdaki komutu kullanın. Çalışan kurulumda anahtarı değiştirdiğinizde `docker compose up -d --build web` çalıştırın.

```sh
docker compose up
```

[Kampanya stüdyosunu açın](http://localhost:8080). Yeni bir veri biriminde şema ve seed otomatik yüklenir. Mevcut proje veritabanında web servisi taslak tablosunu verileri silmeden oluşturur. Portu değiştirmek için .env.example dosyasını .env olarak kopyalayıp APP_PORT değerini düzenleyin. Anahtar yalnızca web servisine aktarılır.

## Kampanya oluşturma

İlk açılışta case’teki örnek brief hazır gelir.

> Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul'daki kullanıcılara %30 indirim hatırlatması gönder. Samimi ama kısa olsun.

**Taslak oluştur** ile kitleyi ve mesaj akışını görün. SMS, email konusu ve gövdesini ayrı düzenleyin. **Onayla ve gönder** ile teslimatları başlatın. **Gönderimler** ekranı kampanyayı kanala göre canlı gösterir. Örnek butonları sepet hatırlatması, şehir bazlı ve tüm kullanıcılara yeni sezon kampanyası sunar. Serbest metin brief de girebilirsiniz. Claude önerisi şema ve segment doğrulamasından geçtikten sonra arayüze aktarılır.

**Gönderimler** sekmesinde kampanyayı seçin. Üstteki sayaçlar tüm işlerin ilerlemesini gösterir. Alttaki **Mesaj gönderilen kullanıcılar** tablosuna başarılı her kanal teslimatı için bir satır eklenir. **Tablolar** sekmesinde kullanıcıları, ürünleri, kullanıcı olaylarını ve kampanyaları 25’er kayıtlık sayfalarda inceleyebilirsiniz.

## Mesaj ve teslimat kuralları

- Model yanıtındaki `segment` kitleyi, `subject` e-posta konusunu, `message` ilk SMS ve e-posta metnini verir. Backend yanıtı JSON şemasıyla doğrular ve segmenti parametreli SQL’e derler.
- `{{first_name}}` ve `{{last_name}}` her alıcı için doldurulur. Kişiselleştirilmiş SMS en fazla 160, e-posta konusu en fazla 80 karakter olabilir. Limit aşılırsa onay işlemi geri alınır.
- Worker, gönderimden hemen önce kanal iznini ve iletişim adresini tekrar kontrol eder. Her kanal, yeniden denemeler dahil saniyede en fazla 100 gönderim denemesine izin verir.
- Sağlayıcı 429 veya 5xx döndürürse worker 1, 2 ve 4 saniye sonra yeniden dener. Dördüncü başarısız denemede iş kapanır. Tekrarlanan onay aynı kampanyayı döndürür. Aynı kampanyada kullanıcı ve kanal çifti için tek iş oluşturulur.

## Bileşenler

### Proje kökü

Kök dizin geliştirme ortamını, servisleri ve test komutlarını tanımlar.

- [.env.example](.env.example) — Yerel port ve taslak üretmek için gereken Claude anahtarı için örnek ortam dosyası sağlar.
- [.gitignore](.gitignore) — Yerel ortam ayarlarını, kurulu backend bağımlılıklarını ve geçici test çıktılarını Git kapsamı dışında tutar. Kayıtlı Claude sonuçları istisnadır.
- [compose.yaml](compose.yaml) — PostgreSQL, PHP web servisi ve kuyruk işçisini bağlantıları, portları ve veri birimiyle birlikte başlatır.
- [Makefile](Makefile) — Veritabanı, uygulama, kurulum, tarayıcı ve teslim kontrollerinin çalıştırma komutlarını tanımlar.
- [DECISIONS.md](DECISIONS.md) — Teknik tercihleri, segment dilini ve her case gereksiniminin uygulama ve test karşılığını açıklar.

### Backend

`backend/` brief’i kitle ve mesaj önerisine dönüştürür, insan onayını kaydeder ve gönderimi yürütür.

- [web.php](backend/web.php) — HTTP isteklerini karşılar. Taslak üretimi, onay, tablo okuma, canlı sayaçlar, metrikler ve sağlık kontrolü bu dosyadan sunulur.
- [ClaudeClient.php](backend/ClaudeClient.php) — Brief ve segment şemasını Anthropic Messages API’ye gönderir. Kampanya aracından dönen yapılandırılmış yanıtı doğrulama katmanına verir.
- [claude-response.schema.json](backend/claude-response.schema.json) — Model yanıtında bulunması gereken üç alanı ve tiplerini tanımlar.
- [segment-query.schema.json](backend/segment-query.schema.json) — Segmentin kullanabileceği tabloları, sütunları ve sorgu yapılarını tanımlar.
- [ResponseSchema.php](backend/ResponseSchema.php) — Tam model yanıtını ve içindeki segmenti yerel JSON şemalarıyla doğrular.
- [SelectQuery.php](backend/SelectQuery.php) — Segmenti parametreli bir SELECT sorgusuna çevirir ve PostgreSQL üzerinde planını doğrular.
- [query.php](backend/query.php) — Standart girdiden aldığı segmenti komut satırında derler veya çalıştırır.
- [Delivery.php](backend/Delivery.php) — Kanal izinlerini kontrol eder, kişiselleştirilmiş işleri kuyruğa ekler ve yeniden denemeleri yönetir. Mock sağlayıcı da bu dosyadadır.
- [send.php](backend/send.php) — Komut satırından kampanya kuyruğa ekler. Worker modunda SMS ve e-posta işlerini sürekli işler.
- [composer.json](backend/composer.json) — PHP paket gereksinimlerini tanımlar.
- [composer.lock](backend/composer.lock) — Kurulumda kullanılacak PHP paket sürümlerini sabitler.
- [Dockerfile](backend/Dockerfile) — Composer bağımlılıklarını ve PostgreSQL sürücüsünü içeren PHP imajını oluşturur.

### Frontend

`frontend/` kampanya stüdyosunu, gönderim takibini ve veri tablolarını tarayıcıda gösterir.

- [index.html](frontend/index.html) — Vue ekran şablonlarını, formları, gezinme düğmelerini ve ortak kayıt tablosunu tanımlar.
- [app.js](frontend/app.js) — Vue durumunu, tablo sayfalamasını, API çağrılarını, taslak akışını ve canlı gönderim güncellemelerini yönetir.
- [style.css](frontend/style.css) — Sayfa düzenini, tabloları, formları ve mobil görünümü biçimlendirir.

### Frontend bağımlılıkları

`frontend/vendor/` Vue’nun tarayıcıda kullanılan yerel kopyasını ve lisansını taşır.

- [vue-3.5.39.js](frontend/vendor/vue-3.5.39.js) — Vue 3.5.39 çalışma zamanını ve şablon derleyicisini tarayıcıya sunar.
- [vue-LICENSE](frontend/vendor/vue-LICENSE) — Yerel Vue dağıtımının lisans metnini içerir.

### Veritabanı

`database/init/` boş PostgreSQL veritabanını dosya sırasına göre hazırlar.

- [01-schema.sql](database/init/01-schema.sql) — Kullanıcı, ürün, olay ve kampanya tablolarını, kısıtlarını ve indekslerini oluşturur.
- [02-seed.sql](database/init/02-seed.sql) — 5.000 sahte kullanıcı, 100 ürün, 10.000 olay ve 100 örnek kampanya yükler.
- [03-delivery.sql](database/init/03-delivery.sql) — Gönderim kuyruğunu, kanal saatlerini ve mock teslimat kayıtlarını oluşturur.
- [04-drafts.sql](database/init/04-drafts.sql) — Taslakları ve onaylanan kampanyayla bağlantılarını saklayan tabloyu oluşturur.

### Veritabanı testleri

`database/tests/` başlangıç verisini ve PostgreSQL kısıtlarını sınar.

- [test-db.sql](database/tests/test-db.sql) — Kayıt sayılarını, olay zincirlerini, izin dağılımını, benzersizliği ve geçersiz ilişkilerin reddini kontrol eder.

### Backend testleri

`backend/tests/` küçük bir PostgreSQL veri kümesi üzerinde model sözleşmesini, sorguları, kuyruğu ve HTTP akışını sınar.

- [query-seed.sql](backend/tests/query-seed.sql) — Tekrarlanabilir sorgu ve gönderim sonuçları için küçük, bilinen bir veri kümesi kurar.
- [RandomSegment.php](backend/tests/RandomSegment.php) — Test verisini okuyup farklı birleştirme, filtre ve alt sorgu kombinasyonları üretir.
- [RandomCampaignResponses.php](backend/tests/RandomCampaignResponses.php) — Rastgele geçerli ve bozuk segmentlerle konu ve mesaj içeren deneme yanıtları üretir.
- [SegmentReference.php](backend/tests/SegmentReference.php) — Beklenen segment satırlarını bağımsız hesaplar ve SQL sonuçlarıyla karşılaştırılmalarını sağlar.
- [Validator.php](backend/tests/Validator.php) — Beklenen kanal izinlerini, kişiselleştirilmiş metinleri ve uzunluk sınırlarının sonucunu hesaplar.
- [segment-postgres.php](backend/tests/segment-postgres.php) — Derleyicinin ve PostgreSQL’in kabul etmesi veya reddetmesi gereken örnekleri çalıştırır.
- [random-delivery.php](backend/tests/random-delivery.php) — Rastgele yanıtları doğrulamadan mock teslimata kadar sınar. Vaka sonuçlarını yerel `backend/tests/output/random-queries.json` dosyasına yazar.
- [MockLLM.php](backend/tests/MockLLM.php) — Testler için belirli brief kalıplarından tekrarlanabilir yanıt üretir.
- [router.php](backend/tests/router.php) — Test web sunucusunda uygulamanın HTTP uçlarına MockLLM sağlar.
- [claude-client.php](backend/tests/claude-client.php) — Yerel bir HTTP sunucusuyla Claude istemcisinin istek biçimini, eksik anahtarı, erişim hatasını ve kesilen yanıtı sınar.
- [web-flow.php](backend/tests/web-flow.php) — Geçici PHP web sunucusunda taslak, düzenleme, onay, teslimat, canlı durum ve izleme uçlarını HTTP üzerinden kontrol eder.
- [record-claude-briefs.php](backend/tests/record-claude-briefs.php) — Sekiz brief’i HTTP ile `POST /api/drafts` ucuna gönderir. API yanıtını, beklenen kitleyi ve kanal limitlerini değerlendirip modeli çağıran bu çalıştırmanın sonucunu JSON’a kaydeder.
- [claude-briefs.php](backend/tests/claude-briefs.php) — Kayıtlı JSON dosyasını okur ve `passed` değerlerinden geçen/toplam örnek sayısını yazdırır.
- [case-contract.php](backend/tests/case-contract.php) — Örnek brief’in hedef kitlesini, bozuk model yanıtlarını, gecikmeli teslimi ve dört başarısız denemedeki durum geçişlerini sabit örneklerle sınar.

### Test çıktıları

`backend/tests/output/` testlerin ürettiği JSON dosyalarını saklar. Git bu klasörde yalnızca Claude sonuçlarını izlemeye alabilir.

- [claude-results.json](backend/tests/output/claude-results.json) — Her indeks için brief’i, kayıt sırasında yapılandırılmış Claude modeli tarafından üretilen özgün öneriyi ve kaydedildiği andaki değerlendirme sonucunu saklar.

### Proje ve tarayıcı testleri

`tests/` tek bir sınıfın ötesinde kurulum, kullanıcı akışı ve teslim dosyalarını doğrular.

- [compose.mock.yaml](tests/compose.mock.yaml) — İzole tarayıcı testinde test giriş noktasını ve MockLLM dosyalarını bağlar.
- [summary.py](tests/summary.py) — Her test grubu için geçen/toplam sayısını, PASS veya FAIL durumunu ve kontrollerin dosya ile satır aralığını gösterir. Tam çalıştırmada grup toplamını da verir.
- [compose.sh](tests/compose.sh) — Geçici bir Compose projesi başlatır, seed sıfırlamasını sınar ve yalnız kendi test ortamını temizler.
- [studio.py](tests/studio.py) — Chromium’da örnek brief’i, düzenlenebilir mesajları, kişiselleştirilmiş önizlemeyi, onayı ve canlı teslimat sonucunu sınar.
- [project-files.sh](tests/project-files.sh) — Örnek ortam dosyasını, kurulum komutlarını ve README envanterindeki dosya bağlantılarını denetler.
- [handoff.sh](tests/handoff.sh) — Mevcut Git revizyonunun GitHub/GitLab üzerindeki bir dalda bulunmasını ve oturum çıktısı için dosya varlığını denetler.

### Scripts

`scripts/` yerel geliştirme veritabanının yaşam döngüsünü yönetir.

- [reset-db.sh](scripts/reset-db.sh) — Onay aldıktan sonra uygulama veritabanını yeniden oluşturur, tüm başlangıç SQL dosyalarını yükler ve web ile worker servislerini başlatır.
- [delete-db.sh](scripts/delete-db.sh) — Projenin PostgreSQL konteynerini ve adlandırılmış veri birimini siler. Veri birimindeki tüm veritabanları bu işlemden etkilenir.

## API üzerinden kontrol

```sh
curl http://localhost:8080/api/health
curl http://localhost:8080/api/metrics
curl 'http://localhost:8080/api/tables/users?page=2'
```

`GET /api/metrics` kanal ve duruma göre iş ve deneme sayılarını döndürür. `GET /api/campaigns/{id}/events` seçilen kampanyanın canlı sayaçlarını, `GET /api/campaigns/{id}/jobs?page=1` ise teslim edilen kullanıcı kayıtlarını verir. Özel port kullanıyorsanız örneklerde 8080 yerine `APP_PORT` değerini yazın.

## Seed veritabanını sıfırlama

`./scripts/reset-db.sh` yerel `insider_one` veritabanındaki mevcut kampanya, taslak ve gönderimleri silip seed verisini yeniden yükler. Etkileşimsiz çalıştırmak için `./scripts/reset-db.sh --force` kullanın. Aynı PostgreSQL sunucusundaki diğer veritabanları korunur.

## Test

```sh
make test
make test-query CASES=50 SEED=7
```

Testler geçici veritabanında çalışır. Seed kontrolleri, PostgreSQL segment doğrulaması, rastgele gönderim senaryoları ve HTTP üzerinden taslak → onay → teslimat → dashboard akışı kapsanır. Teknik kararlar, gereksinim tablosu ve çalıştırılabilir model yanıtı örneği `DECISIONS.md` içindedir.


Varsayılan test çalıştırması 1.000 rastgele gönderim senaryosu içerir. Bir senaryoyu yeniden üretmek için aynı `SEED` ve `CASES` değerlerini verin.

`make test` temiz Compose kurulumu ile seed sıfırlamasını da ayrı bir projede sınar. Tarayıcı testini çalıştırmak için Python Playwright ve Chromium kurulu olmalıdır (`python3 -m pip install playwright`, gerekirse `python3 -m playwright install chromium`). Tarayıcı ve teslim kontrolleri de `make test` kapsamındadır. Bunları tek başına çalıştırmak için `make test-browser` ve `make test-handoff` kullanabilirsiniz.

`make record-claude-briefs` uygulamanın API’sini ayrı bir test veritabanıyla başlatır ve sekiz brief için web servisine aktarılan aynı `.env` ayarlarını kullanır. Her kaydın `Claude output` alanı API’den alınan öneridir. API taslağı kabul ederse, segment beklenen kullanıcıları seçerse ve kişiselleştirilen mesajlar kanal limitlerine uyarsa `passed` değeri true olur. Kayıt tamamlandıktan sonra `make test-claude-briefs` sonuç dosyasını okuyarak özeti yazdırır. Bu test `make test` içinde de çalışır, ücret oluşturmaz ve başarısız örnek varsa hata koduyla çıkar.

## Teslim durumu

Normal kurulum Claude kullanır. Otomatik testler ücretli API çağrısı yapmadan çalışır. Çalışma kopyasında GitHub/GitLab uzak deposu tanımlı değildir ve `ai-sessions/` altında teslim edilmiş Claude oturumu yoktur. Gereksinimlerin kod ve test karşılıkları [DECISIONS.md](DECISIONS.md) içindedir.
