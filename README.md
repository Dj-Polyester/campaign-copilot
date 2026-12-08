# Kampanya Stüdyosu

Pazarlamacı hedef kitleyi ve kampanya mesajını bir brief ile tarif eder. Claude bir kitle kuralı, e-posta konusu ve ortak SMS/e-posta metni önerir. Pazarlamacı kimlere ulaşabileceğini görür, metni düzenler ve gönderimi onaylar. Uygulama, sahte alıcılara yapılan teslimatları yerel mock sağlayıcıda kaydeder.

Geliştirme sohbetlerinin paylaşım bağlantıları “Insider one 1”, “Insider one 2” ve “Insider one 3” sırasıyla [ai-sessions.txt](ai-sessions.txt) dosyasında yer alır.

## Çalıştırma

1. Docker Compose kurulu bir makinede proje köküne geçin. İlk kurulumda ortam dosyasını oluşturun:

   ```sh
   test -f .env || cp .env.example .env
   ```

2. [Claude Console](https://platform.claude.com/settings/keys) üzerinden aldığınız anahtarı `.env` içindeki `ANTHROPIC_API_KEY` alanına yazın. [.env.example, satır 2](.env.example#L2) Modeli, istek zaman aşımını ve taslak deneme sınırını aynı dosyada ayarlayabilirsiniz. [.env.example, satır 3–10](.env.example#L3-L10)

   **Çalışan kurulumda `.env` değişirse** proje kökünde `docker compose up -d` çalıştırın. Compose yapılandırması değişen servisi yeniden oluşturur. [Docker Compose `up` belgeleri](https://docs.docker.com/reference/cli/docker/compose/up/) Claude anahtarı ve model web servisine aktarılır. [compose.yaml, satır 42–48](compose.yaml#L42-L48) Bir sonraki taslak isteği bu değerleri kullanır. [ClaudeClient.php, satır 29–49](backend/ClaudeClient.php#L29-L49) `APP_PORT` değiştiyse stüdyoyu yeni porttan açın. [compose.yaml, satır 50–51](compose.yaml#L50-L51)

3. **İlk kurulumda seed verisini üretin.** Proje kökünde aşağıdaki komutla servisleri başlatın. Compose, `database/init` dizinini PostgreSQL konteynerinin başlangıç dizinine bağlar. [compose.yaml, satır 12–14](compose.yaml#L12-L14) PostgreSQL, veri birimi boşken bu dizindeki betikleri sırayla çalıştırır. [PostgreSQL imajının başlangıç betikleri](https://hub.docker.com/_/postgres#initialization-scripts) İlk betik tabloları oluşturur. [01-schema.sql, satır 11–59](database/init/01-schema.sql#L11-L59) Ardından seed betiği 5.000 kullanıcı, 100 ürün, 10.000 kullanıcı olayı ve 100 örnek kampanya ekler. [02-seed.sql, satır 6–85](database/init/02-seed.sql#L6-L85)

```sh
docker compose up
```

[Kampanya Stüdyosu](http://localhost:8080) varsayılan olarak 8080 portunda açılır. Backend kodunu değiştirdiğinizde `docker compose up -d --build web worker` ile PHP servislerini güncelleyin. Frontend kodu değiştiğinde `docker compose up -d --build web` çalıştırıp sayfayı yenileyin. Tip kontrolü ve Vite derlemesi imaj oluşturulurken çalışır. [Dockerfile, satır 1–10](frontend/Dockerfile#L1-L10)

4. **Mevcut veriyi sıfırlamak istediğinizde** proje kökünde aşağıdaki komutu çalıştırın ve soruya `y` yanıtını verin. [reset-db.sh, satır 6–13](scripts/reset-db.sh#L6-L13) Bu isteğe bağlı adım, taslakları, kampanyaları ve teslimatları içeren `insider_one` veritabanını silip yeniden oluşturur. [reset-db.sh, satır 15–19](scripts/reset-db.sh#L15-L19)

```sh
./scripts/reset-db.sh
```

Betik web ve worker servislerini durdurur. [reset-db.sh, satır 16–17](scripts/reset-db.sh#L16-L17) Veritabanını yeniden oluşturup şema ve seed betiklerini sırayla yükler. [reset-db.sh, satır 18–22](scripts/reset-db.sh#L18-L22) Yükleme bitince web ve worker servislerini yeniden başlatır. [reset-db.sh, satır 24–25](scripts/reset-db.sh#L24-L25) Etkileşimsiz çalıştırmak için `./scripts/reset-db.sh --force` kullanabilirsiniz. [reset-db.sh, satır 6–13](scripts/reset-db.sh#L6-L13) Açık tarayıcı sekmesini yenileyin. Sıfırlamadan önce açık bir taslağınız varsa **Taslak oluştur** ile yeniden üretin.

5. Testler için Make, Python 3, Playwright ve Chromium gerekir. Python bağımlılıklarını bir sanal ortamda kurup proje kökünden testleri çalıştırın:

```sh
python3 -m venv /tmp/insider-one-venv
. /tmp/insider-one-venv/bin/activate
python -m pip install playwright
python -m playwright install --with-deps chromium
make test
```

`make test` her vaka için dosya yolunu, satırı ve `PASS` veya `FAIL` sonucunu yazar; başarısız satırda hata nedeni de görünür. [run.py, satır 119–129](tests/run.py#L119-L129) Son satırda toplam geçen test sayısı yer alır. [run.py, satır 133–134](tests/run.py#L133-L134) Tam hata çıktısı için `TEST_VERBOSE=1 make test` çalıştırın. [run.py, satır 125–128](tests/run.py#L125-L128) Çalıştırıcı, vakalar arasında küçük test verisini yeniden yükler. [run.py, satır 55–62](tests/run.py#L55-L62) `make test-browser` arayüzü, `make test-db` veritabanını, `make test-query CASES=50 SEED=7` backend vakalarını ve rastgele karşılaştırmayı çalıştırır. [run.py, satır 83–97](tests/run.py#L83-L97)

`make validate-claude-results` kayıtlı yanıtları şemaya göre doğrular. Yeni bir yanıt dosyası için `make validate-claude-results CLAUDE_INPUT=dosya.json` çalıştırın. [Makefile, satır 8–15](Makefile#L8-L15) Her doğrulamadan sonra yalnızca geçen sorguları brief ile karşılaştırıp son `passed` kararını kaydedin. [DECISIONS.md, Test stratejisi](DECISIONS.md#211-test-stratejisi) `make test-claude-briefs` kayıtlı kararları sayar ve başarısız brief indekslerini listeler. [claude-briefs.php, satır 9–21](backend/tests/claude-briefs.php#L9-L21)

## Program akışı

Örnek brief: *“Son 30 günde sepetine ürün ekleyip alışveriş yapmayan İstanbul’daki kullanıcılara %30 indirim hatırlatması gönder. Samimi ama kısa olsun.”*

1. **Kitle çıkarılır.** **Taslak oluştur** düğmesi brief’i backend’e gönderir. [app.ts, satır 228–231](frontend/app.ts#L228-L231) Claude, araç tanımına eklenen segment şemasına göre bir kitle kuralı üretir. [ClaudeClient.php, satır 34–56](backend/ClaudeClient.php#L34-L56) Backend kuralı doğrular, parametreli SQL’e çevirir ve PostgreSQL’e sorgunun planını kontrol ettirir. [SelectQuery.php, satır 35–63](backend/SelectQuery.php#L35-L63) Backend eşleşen ve ulaşılabilir tekil kullanıcı sayılarını hesaplar. [web.php, satır 32–47](backend/web.php#L32-L47) Stüdyo bu sayıları kitle önizlemesinde gösterir. [index.html, satır 73–85](frontend/index.html#L73-L85) Taslak hazır olduğunda ulaşılabilir kullanıcılar formun altında listelenir. [index.html, satır 69–70](frontend/index.html#L69-L70)

2. **Mesajlar üretilir.** Segment, konu ve mesaj aynı öneride gelir. [claude-response.schema.json, satır 4–11](backend/claude-response.schema.json#L4-L11) Claude istemcisi gelen JSON parçalarını akış ayrıştırıcısına verir. [ClaudeClient.php, satır 113–133](backend/ClaudeClient.php#L113-L133) Ayrıştırıcı konu ve mesaj metnini parça parça iletir. [ProposalStream.php, satır 63–72](backend/ProposalStream.php#L63-L72) Backend bunları tarayıcıya SSE olayları olarak gönderir. [web.php, satır 141–157](backend/web.php#L141-L157) Stüdyo önce konuyu kelime kelime gösterir, ardından ortak SMS ve e-posta metnini doldurur. [app.ts, satır 208–227](frontend/app.ts#L208-L227) Doğrulama başarısız olursa backend reddedilen çıktıyı ve hata nedenini Claude’a geri gönderir. [web.php, satır 159–188](backend/web.php#L159-L188) Tarayıcı önceki önizlemeyi temizler. [app.ts, satır 231–239](frontend/app.ts#L231-L239) Varsayılan deneme sınırı üçtür. [compose.yaml, satır 40](compose.yaml#L40) Son hata kullanıcıya bir hata koduyla bildirilir. [web.php, satır 17–22](backend/web.php#L17-L22) Teknik ayrıntılar ve elde edilen model çıktısı `docker compose logs -f web` ile incelenebilir. [web.php, satır 245–261](backend/web.php#L245-L261)

3. **İnsan onaylar.** Pazarlamacı konuyu ve ortak mesajı düzenleyip kişiselleştirilmiş önizlemeyi açar. [index.html, satır 48–62](frontend/index.html#L48-L62) **Onayla ve gönder** düzenlenen metinleri taslağın onay adresine gönderir. [app.ts, satır 262–266](frontend/app.ts#L262-L266) Backend taslağı kilitler ve kampanyayı bir kez oluşturur. [web.php, satır 205–222](backend/web.php#L205-L222) İzinli alıcılar için kişiselleştirilmiş işler kuyruğa yazılır. [Delivery.php, satır 24–46](backend/Delivery.php#L24-L46) Onay başarılı olunca stüdyo **Gönderimler** sekmesini yeni kampanya seçili olarak açar. [app.ts, satır 267–282](frontend/app.ts#L267-L282)

4. **Gönderilir.** Worker SMS ve e-posta kuyruklarını işler. [send.php, satır 14–22](backend/send.php#L14-L22) Gönderimden önce kullanıcının güncel izni ve adresi kontrol edilir. [Delivery.php, satır 61–82](backend/Delivery.php#L61-L82) Mock sağlayıcı gecikme, 429 veya 503 üretebilir. [Delivery.php, satır 115–126](backend/Delivery.php#L115-L126) Başarılı teslimatı mock gelen kutusuna kaydeder. [Delivery.php, satır 127–129](backend/Delivery.php#L127-L129) Worker geçici hatalarda 1, 2 ve 4 saniye sonra tekrar dener. [Delivery.php, satır 83–96](backend/Delivery.php#L83-L96)

5. **Canlı izlenir.** Backend seçili kampanyanın ilerlemesini SSE olaylarıyla yayınlar. [web.php, satır 223–241](backend/web.php#L223-L241) Gönderimler ekranı olay geldikçe sayaçları günceller. [app.ts, satır 285–300](frontend/app.ts#L285-L300) Kanal bazında bekleyen, gönderilen, atlanan ve başarısız işler izlenebilir. [index.html, satır 108–140](frontend/index.html#L108-L140) Alıcı tablosu her başarılı kanal teslimatı için bir satır gösterir. [web.php, satır 125–130](backend/web.php#L125-L130) **Tablolar** sekmesinde kullanıcılar, ürünler, kullanıcı olayları ve kampanyalar incelenebilir. [app.ts, satır 77–89](frontend/app.ts#L77-L89) Kayıtlar 25’er satırlık sayfalarda döner. [web.php, satır 60–72](backend/web.php#L60-L72)

## API endpointleri

Varsayılan adres `http://localhost:8080`. [compose.yaml, satır 50–51](compose.yaml#L50-L51) POST isteklerinde `Content-Type: application/json` kullanılır. [web.php, satır 91–105](backend/web.php#L91-L105) Sayfalı uçlar `?page=1` ile başlar, `rows` ve sonraki sayfanın varlığını belirten `hasMore` alanlarını döndürür. [web.php, satır 60–72](backend/web.php#L60-L72)

| Yöntem ve yol | Girdi ve sonuç |
|---|---|
| `POST /api/drafts` | `{"brief":"…"}` alır. [web.php, satır 134–139](backend/web.php#L134-L139) Kitle ve içerik parçalarını SSE ile iletir. [web.php, satır 141–157](backend/web.php#L141-L157) Taslak kaydedilince `ready` olayı gönderilir. [web.php, satır 190–198](backend/web.php#L190-L198) `Accept: application/json` ile taslak kimliği, öneri ve kitle sayıları tek yanıtta gelir. [web.php, satır 193–197](backend/web.php#L193-L197) |
| `GET /api/drafts/{uuid}/recipients` | Taslağın segmentindeki ulaşılabilir kullanıcıları onaydan önce sayfalı listeler. [web.php, satır 112–122](backend/web.php#L112-L122) |
| `POST /api/drafts/{uuid}/approve` | `subject`, `sms` ve `email` metinlerini alır. [web.php, satır 199–204](backend/web.php#L199-L204) Aynı taslak tekrar onaylanırsa mevcut kampanyanın kimliğini döndürür. [web.php, satır 205–222](backend/web.php#L205-L222) |
| `GET /api/campaigns` | Son 50 onaylı kampanyanın kimliğini, brief’ini ve oluşturulma zamanını listeler. [web.php, satır 131–133](backend/web.php#L131-L133) |
| `GET /api/campaigns/{id}/events` | SSE üzerinden kanal ve durum sayaçlarını, brief’i ve tamamlanma bilgisini yayınlar. [web.php, satır 223–241](backend/web.php#L223-L241) |
| `GET /api/campaigns/{id}/jobs` | Başarılı teslimatları kullanıcı bilgileriyle birlikte sayfalı döndürür. [web.php, satır 125–130](backend/web.php#L125-L130) |
| `GET /api/tables/{tablo}` | `users`, `products`, `user_events` veya `campaigns` kayıtlarını kimlik sırasıyla sayfalı döndürür. [web.php, satır 123–124](backend/web.php#L123-L124) |
| `GET /api/metrics` | Metrik uç noktası tüm kampanyalar için `counts` fonksiyonunu çağırır. [web.php, satır 110–111](backend/web.php#L110-L111) Bu fonksiyon iş ve deneme sayılarını kanal ve duruma göre gruplar. [web.php, satır 50–57](backend/web.php#L50-L57) |
| `GET /api/health` | Kuyruk ve taslak tablolarına erişimi denetler. [web.php, satır 106–108](backend/web.php#L106-L108) Başarı yanıtında durum, model ve sağlayıcı bilgisi bulunur. [web.php, satır 109](backend/web.php#L109) |

## Bileşenler

### Bileşenler arası akış

![Kampanya stüdyosundan Claude ile taslak üretimine, PostgreSQL kuyruğundan mock teslimata kadar veri akışı](docs/images/kampanya-akisi.png)

| Bileşen | Görevi ve diğer bileşenlerle bağlantısı |
|---|---|
| Kampanya stüdyosu (Vue) | Brief’i web API’ye gönderir ve gelen içerik parçalarıyla editörü doldurur. [app.ts, satır 208–259](frontend/app.ts#L208-L259) Pazarlamacı onaylayınca seçili kampanyanın Gönderimler ekranını açar ve API’nin SSE bağlantısından gelen sayaçları gösterir. [app.ts, satır 262–299](frontend/app.ts#L262-L299) |
| PHP web API | Taslak isteğinde Claude istemcisini çağırır, öneriyi doğrulatır ve kitleyi hesaplatır. Düzeltilmesi gereken bir öneride hata bilgisini istemciye geri verir. [web.php, satır 151–188](backend/web.php#L151-L188) Doğrulanmış taslağı saklar. Onay isteğinde taslağı kilitler ve gönderim işlerini oluşturan `Delivery::enqueue()` metodunu çağırır. [web.php, satır 190–222](backend/web.php#L190-L222) |
| Claude istemcisi ve Claude API | `ClaudeClient`, brief’i ve kampanya şemasını Claude’a gönderir. [ClaudeClient.php, satır 29–59](backend/ClaudeClient.php#L29-L59) Akış sırasında `ProposalStream` segmenti ve metin parçalarını ayıklar. [ProposalStream.php, satır 16](backend/ProposalStream.php#L16) Web API bu verilerle tarayıcıya kitle ve içerik olaylarını iletir. [web.php, satır 141–156](backend/web.php#L141-L156) |
| Doğrulama ve sorgu | Opis kampanya önerisini ve içindeki segmenti yerel JSON şemalarına göre kontrol eder. [ResponseSchema.php, satır 12–21](backend/ResponseSchema.php#L12-L21) `SelectQuery` segmentten parametreli SQL üretip PostgreSQL’e sorgu planını kontrol ettirir. [SelectQuery.php, satır 35–62](backend/SelectQuery.php#L35-L62) Web API bu sorguyla eşleşen ve her kanalda ulaşılabilen kullanıcıları sayar. [web.php, satır 32–47](backend/web.php#L32-L47) |
| PostgreSQL ve gönderim kuyruğu | Onayda kampanya ve izinli kullanıcıların kanal bazlı işleri birlikte yazılır. [Delivery.php, satır 15–47](backend/Delivery.php#L15-L47) API, iş durumlarını bu veritabanından okuyup Gönderimler ekranına yayınlar. [web.php, satır 232–239](backend/web.php#L232-L239) |
| Gönderim worker’ı | Web isteğinden ayrı çalışan PHP süreci, kuyrukta SMS ve e-posta işi arar. [send.php, satır 14–22](backend/send.php#L14-L22) İşlem sırası gelen kayıtta kanal hızını ve alıcının güncel iznini kontrol eder. Sağlayıcı yanıtına göre işi tamamlar, yeniden denemeye bırakır veya hatalı olarak işaretler. [Delivery.php, satır 54–96](backend/Delivery.php#L54-L96) |
| Mock sağlayıcı | Worker’ın çağırdığı yerel PHP sınıfıdır. Gecikme, 429 veya 503 yanıtı üretebilir. Başarılı gönderimde worker ile aynı veritabanı bağlantısını kullanarak teslim kaydını yazar. [Delivery.php, satır 105–130](backend/Delivery.php#L105-L130) |

### Veritabanı şeması

![Sekiz PostgreSQL tablosunun sütunları, anahtarları ve aralarındaki ilişkiler](docs/images/veritabani-semasi.png)

| Tablolar | İlişkinin anlamı |
|---|---|
| `users`, `products`, `user_events` | Her olay bir kullanıcıya ve bir ürüne bağlıdır. Bir kullanıcının veya ürünün birden çok olayı olabilir. Segment sorgusu bu bağlarla örneğin belirli bir ürünü sepete ekleyen kullanıcıları bulur. [01-schema.sql, satır 12–46](database/init/01-schema.sql#L12-L46) |
| `campaign_drafts`, `campaigns` | Taslak, brief’i ve Claude’un önerisini saklar. Onaya kadar `campaign_id` boş kalır. Onayda kampanya kimliği taslağa yazılır. [web.php, satır 190–221](backend/web.php#L190-L221) Bu alanın benzersiz olması bir kampanyanın en fazla bir taslağa bağlanmasını sağlar. [04-drafts.sql, satır 1–7](database/init/04-drafts.sql#L1-L7) |
| `delivery.jobs`, `campaigns`, `users` | Her iş bir kampanyanın bir kullanıcıya tek bir kanaldan gönderimini temsil eder. Aynı kullanıcı iki kanaldan da alıcıysa iki iş açılabilir. `(campaign_id, user_id, channel)` kısıtı aynı kanal için ikinci işi engeller. [03-delivery.sql, satır 9–21](database/init/03-delivery.sql#L9-L21) |
| `delivery.channel_clock`, `delivery.jobs` | SMS ve e-posta için son gönderim denemesi ayrı birer satırda tutulur. [03-delivery.sql, satır 22–26](database/init/03-delivery.sql#L22-L26) Şemadaki kesikli ok, worker’ın işleri `channel` değeri üzerinden ilgili saat kaydıyla eşleştirmesini gösterir. [Delivery.php, satır 58–69](backend/Delivery.php#L58-L69) |
| `delivery.mock_inbox`, `delivery.jobs` | Başarılı mock teslimat, ilgili işin kimliğiyle kaydedilir. `job_id` hem yabancı anahtar hem birincil anahtar olduğu için bir işin en fazla bir teslim kaydı olabilir. [03-delivery.sql, satır 27–33](database/init/03-delivery.sql#L27-L33) |

### Proje kökü

Kök dizin geliştirme ortamını, servisleri ve test komutlarını tanımlar.

- [.env.example](.env.example) — Web portu, Claude anahtarı, model ve taslak deneme sınırı için ortam ayarlarını listeler.
- [.gitignore](.gitignore) — Yerel ortam ayarlarını, kurulu backend bağımlılıklarını ve geçici test çıktılarını Git kapsamı dışında tutar. Kayıtlı Claude sonuçları istisnadır.
- [compose.yaml](compose.yaml) — PostgreSQL, PHP web servisi ve kuyruk işçisini bağlantıları, portları ve veri birimiyle birlikte başlatır.
- [Makefile](Makefile) — Katman testlerini ve kayıtlı Claude yanıtlarını şemaya göre doğrulayan komutu tanımlar.
- [DECISIONS.md](DECISIONS.md) — Teknik tercihleri, gerekçelerini ve segment dilini örneklerle açıklar.

### Backend

`backend/` brief’i kitle ve mesaj önerisine dönüştürür, insan onayını kaydeder ve gönderimi yürütür.

- [web.php](backend/web.php) — HTTP isteklerini karşılar. Taslak üretimi, onay, tablo okuma, canlı sayaçlar, metrikler ve sağlık kontrolü bu dosyadan sunulur.
- [ProposalStream.php](backend/ProposalStream.php) — Claude’un kısmi JSON girdisinden konu ve mesaj karakterlerini ayıklar. Bölünmüş kaçış dizilerini tamamlanınca iletir.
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
- [app.ts](frontend/app.ts) — Vue durumunu, tablo sayfalamasını, API çağrılarını, taslak akışını ve canlı gönderim güncellemelerini yönetir.
- [types.ts](frontend/types.ts) — Taslak, kitle, kampanya ve akış olaylarının TypeScript tiplerini tanımlar.
- [tsconfig.json](frontend/tsconfig.json) — TypeScript’in sıkı tip denetimini etkinleştirir.
- [vite.config.ts](frontend/vite.config.ts) — Vue şablon derleyicisini ve PHP’nin sunduğu çıktı dosyalarını seçer.
- [package.json](frontend/package.json) — Frontend bağımlılıklarını ve tip kontrolünü izleyen derleme komutunu tanımlar.
- [package-lock.json](frontend/package-lock.json) — Derlemede kurulacak bağımlılık sürümlerini sabitler.
- [Dockerfile](frontend/Dockerfile) — Arayüzü Node ile derler ve çıktıyı PHP web imajına kopyalar.
- [.dockerignore](frontend/.dockerignore) — Yerel bağımlılıkları, derleme çıktısını ve tarayıcı testlerini imajın derleme bağlamından çıkarır.
- [style.css](frontend/style.css) — Sayfa düzenini, tabloları, formları ve mobil görünümü biçimlendirir.

### Frontend testleri

`frontend/tests/` stüdyonun kullanıcı akışını Chromium’da sınar ve bu test için mock servisi yapılandırır.

- [segment.py](frontend/tests/segment.py) — Geçersiz segmentten sonra hata kodunun gösterildiğini ve onayın sunulmadığını sınar.
- [consent.py](frontend/tests/consent.py) — Önizlemedeki tüm kullanıcı kimliklerini beklenen izinli alıcılarla karşılaştırır.
- [limits.py](frontend/tests/limits.py) — Unicode metinle iki editörde sınır aşımını dener.
- [personalization.py](frontend/tests/personalization.py) — Ad ve soyad değişkenlerini düzenleyip kişiselleştirilmiş önizlemeyi kontrol eder.
- [queue.py](frontend/tests/queue.py) — Worker dururken iki işin beklediğini, başlatılınca tamamlandığını gözler.
- [retry.py](frontend/tests/retry.py) — Onay isteğini tekrarlar ve teslimat tablosunda iki satır bulunduğunu kontrol eder.
- [tracking.py](frontend/tests/tracking.py) — Onay sonrası yönlendirmeyi, canlı tamamlanmayı ve başarılı teslimat tablosunu sınar.
- [structured.py](frontend/tests/structured.py) — Düzeltilen metni ve deneme sınırında onayın engellenmesini kontrol eder.
- [mock.py](frontend/tests/mock.py) — Anahtarsız mock ortamında konu akışını, oluşturulan taslağı ve kitle sayısını gözler.
- [browser.py](frontend/tests/browser.py) — Her dosya için temiz tarayıcı bağlamı açar, brief ve onay işlemlerini paylaşır.

### Veritabanı

`database/init/` boş PostgreSQL veritabanını dosya sırasına göre hazırlar.

- [01-schema.sql](database/init/01-schema.sql) — Kullanıcı, ürün, olay ve kampanya tablolarını, kısıtlarını ve indekslerini oluşturur.
- [02-seed.sql](database/init/02-seed.sql) — 5.000 sahte kullanıcı, 100 ürün, 10.000 olay ve 100 örnek kampanya yükler.
- [03-delivery.sql](database/init/03-delivery.sql) — Gönderim kuyruğunu, kanal saatlerini ve mock teslimat kayıtlarını oluşturur.
- [04-drafts.sql](database/init/04-drafts.sql) — Taslakları ve onaylanan kampanyayla bağlantılarını saklayan tabloyu oluşturur.

### Veritabanı testleri

`database/tests/` geçici PostgreSQL veritabanındaki sonuçları PDO üzerinden doğrular. Hangi modelin kullanıldığı veritabanından gözlenemediği için mock LLM bu katmanda test edilmez.

- [segment.php](database/tests/segment.php) — Segmentten derlenen sorgunun PostgreSQL’de seçtiği kullanıcı kimliklerini karşılaştırır.
- [consent.php](database/tests/consent.php) — Teslim makbuzlarını iş ve kullanıcı kayıtlarıyla birleştirerek kanal izinlerini denetler.
- [limits.php](database/tests/limits.php) — Gerçek iş satırlarına sınırdaki ve sınırı aşan değerleri yazarak PostgreSQL kısıtlarını sınar.
- [personalization.php](database/tests/personalization.php) — Kuyrukta saklanan konu ve metinleri alıcı bazında karşılaştırır.
- [queue.php](database/tests/queue.php) — Bekleyen iş sayısını ve bir kanalın saat kilidinin diğer kanala etkisini kontrol eder.
- [retry.php](database/tests/retry.php) — Tekrarlı onay, geçici hata ve başarılı retry sonrası iş ve makbuz kayıtlarını kontrol eder.
- [tracking.php](database/tests/tracking.php) — API metriklerini bağımsız PostgreSQL toplamlarıyla karşılaştırır.
- [structured.php](database/tests/structured.php) — Reddedilen önerinin kaydedilmediğini ve düzeltilen önerinin saklandığını doğrular.

### Backend testleri

`backend/tests/` küçük bir PostgreSQL veri kümesi üzerinde model sözleşmesini, sorguları, kuyruğu ve HTTP akışını sınar.

- [segment.php](backend/tests/segment.php) — Geçerli ve geçersiz segmentleri derler, ham SQL segmentini API’ye gönderip reddini denetler.
- [consent.php](backend/tests/consent.php) — Kuyruktan sonra SMS iznini kaldırır, yalnız izinli e-postanın teslimini bekler.
- [limits.php](backend/tests/limits.php) — HTTP onayında 80/160 sınırlarının kabulünü ve bir fazla karakterin reddini sınar.
- [personalization.php](backend/tests/personalization.php) — İki farklı alıcının adını ve soyadını teslim edilen metinlerle karşılaştırır.
- [queue.php](backend/tests/queue.php) — Onay sırasında teslimat yapılmadığını ve her kanalın gerçek sağlayıcı çağrıları arasında en az 10 ms bulunduğunu ölçer.
- [retry.php](backend/tests/retry.php) — 429 ve 503 için bekleme sürelerini, son durumu ve tekrar onayı sınar.
- [tracking.php](backend/tests/tracking.php) — Sağlık yanıtı, kanal metrikleri ve son SSE olayını HTTP üzerinden kontrol eder.
- [structured.php](backend/tests/structured.php) — Yerel Messages sunucusuyla araç girdisini, akışı, doğrulama geri bildirimini ve deneme sınırını sınar.
- [mock.php](backend/tests/mock.php) — API anahtarı boşken Ankara brief’inden beklenen taslağı ister.
- [support.php](backend/tests/support.php) — PHP vakaları için HTTP, PostgreSQL ve deterministik sağlayıcı yardımcılarını sunar.
- [query-seed.sql](backend/tests/query-seed.sql) — Tekrarlanabilir sorgu ve gönderim sonuçları için küçük, bilinen bir veri kümesi kurar.
- [RandomSegment.php](backend/tests/RandomSegment.php) — Test verisini okuyup farklı birleştirme, filtre ve alt sorgu kombinasyonları üretir.
- [RandomCampaignResponses.php](backend/tests/RandomCampaignResponses.php) — Rastgele geçerli ve bozuk segmentlerle konu ve mesaj içeren deneme yanıtları üretir.
- [SegmentReference.php](backend/tests/SegmentReference.php) — Beklenen segment satırlarını bağımsız hesaplar ve SQL sonuçlarıyla karşılaştırılmalarını sağlar.
- [Validator.php](backend/tests/Validator.php) — Beklenen kanal izinlerini, kişiselleştirilmiş metinleri ve uzunluk sınırlarının sonucunu hesaplar.
- [random-delivery.php](backend/tests/random-delivery.php) — Rastgele yanıtları doğrulamadan mock teslimata kadar sınar. Vaka sonuçlarını yerel `backend/tests/output/random-queries.json` dosyasına yazar.
- [MockLLM.php](backend/tests/MockLLM.php) — Testler için belirli brief kalıplarından tekrarlanabilir yanıt üretir.
- [router.php](backend/tests/router.php) — Test web sunucusunda uygulamanın HTTP uçlarına MockLLM sağlar.
- [validate-claude-results.php](backend/tests/validate-claude-results.php) — Özgün yanıtları Opis ile doğrulayıp elle incelemenin başlayacağı `claude-results.json` dosyasını yazar.
- [claude-briefs.php](backend/tests/claude-briefs.php) — Kayıtlı JSON dosyasını okur ve `passed` değerlerinden geçen/toplam örnek sayısını yazdırır.

### Test çıktıları

`backend/tests/output/` testlerin ürettiği JSON dosyalarını saklar. Git bu klasörde yalnızca Claude sonuçlarını izlemeye alabilir.

- [claude-results.json](backend/tests/output/claude-results.json) — Her brief için özgün Claude yanıtını ve son `passed` kararını saklar.

### Proje testleri

`tests/` katmanların ortak çalıştırıcısını ve izole Compose ayarlarını içerir.

- [run.py](tests/run.py) — Vaka dosyalarını çalıştırır, her dosyanın sonucunu ve kaynak satırını raporlar, geçici projeyi temizler.
- [compose.yaml](tests/compose.yaml) — Gerçek anahtarı temizler, küçük test seed’ini ve mock HTTP giriş noktasını bağlar.

### Scripts

`scripts/` yerel geliştirme veritabanının yaşam döngüsünü yönetir.

- [reset-db.sh](scripts/reset-db.sh) — Onay aldıktan sonra uygulama veritabanını yeniden oluşturur, tüm başlangıç SQL dosyalarını yükler ve web ile worker servislerini başlatır.

## Case gereksinimleri

| Gereksinim | Bileşenlerde nasıl karşılanıyor? | Testte nasıl doğrulanıyor? | `make test` çıktısındaki adı |
|---|---|---|---|
| **Fonksiyonel · Kitle** — Claude’un ürettiği segment backend’de doğrulanır. LLM çıktısı doğrudan SQL olarak çalıştırılmaz. | Derleyici JSON şemasını uygular, doğrulanmış ifadelerden parametreli sorgu oluşturur ve PostgreSQL planını kontrol eder. [SelectQuery.php, satır 35–63](backend/SelectQuery.php#L35-L63) | Geçerli ve geçersiz segmentleri derler, ham SQL segmentini API’ye gönderip reddini denetler. [backend/segment.php, satır 128](backend/tests/segment.php#L128) Geçersiz segmentten sonra hata kodunun gösterildiğini ve onayın sunulmadığını sınar. [frontend/segment.py, satır 8](frontend/tests/segment.py#L8) Segmentten derlenen sorgunun PostgreSQL’de seçtiği kullanıcı kimliklerini karşılaştırır. [database/segment.php, satır 12](database/tests/segment.php#L12) | Segment doğrulama |
| **Fonksiyonel · Kitle** — İzni olmayan kullanıcıya o kanaldan mesaj gönderilmez. | Kuyruğa eklenirken her kanal için izin ve adres kontrol edilir. [Delivery.php, satır 24–31](backend/Delivery.php#L24-L31) Gönderim anında güncel değerler tekrar okunur. [Delivery.php, satır 61–85](backend/Delivery.php#L61-L85) | Kuyruktan sonra SMS iznini kaldırır, yalnız izinli e-postanın teslimini bekler. [backend/consent.php, satır 7](backend/tests/consent.php#L7) Önizlemedeki tüm kullanıcı kimliklerini beklenen izinli alıcılarla karşılaştırır. [frontend/consent.py, satır 8](frontend/tests/consent.py#L8) Teslim makbuzlarını iş ve kullanıcı kayıtlarıyla birleştirerek kanal izinlerini denetler. [database/consent.php, satır 20](database/tests/consent.php#L20) | Kanal izni |
| **Fonksiyonel · İçerik** — SMS en fazla 160, e-posta konusu en fazla 80 karakterdir. | Form konu ve mesaj alanlarının sınırlarını tanımlar. [index.html, satır 52–55](frontend/index.html#L52-L55) Editör sınırı aşan karakterleri kırpar. [app.ts, satır 180–191](frontend/app.ts#L180-L191) PostgreSQL kişiselleştirme sonrası uzunluğu denetler. [03-delivery.sql, satır 14–15](database/init/03-delivery.sql#L14-L15) | HTTP onayında 80/160 sınırlarının kabulünü ve bir fazla karakterin reddini sınar. [backend/limits.php, satır 8](backend/tests/limits.php#L8) Unicode metinle iki editörde sınır aşımını dener. [frontend/limits.py, satır 7](frontend/tests/limits.py#L7) Gerçek iş satırlarına sınırdaki ve sınırı aşan değerleri yazarak PostgreSQL kısıtlarını sınar. [database/limits.php, satır 13](database/tests/limits.php#L13) | Karakter sınırları |
| **Fonksiyonel · İçerik** — `{{first_name}}` gibi kişiselleştirme değişkenleri desteklenir. | Kuyruğa yazılan konu ve mesajda `{{first_name}}` ile `{{last_name}}` alıcının adı ve soyadıyla doldurulur. [Delivery.php, satır 20–46](backend/Delivery.php#L20-L46) | İki farklı alıcının adını ve soyadını teslim edilen metinlerle karşılaştırır. [backend/personalization.php, satır 9](backend/tests/personalization.php#L9) Ad ve soyad değişkenlerini düzenleyip kişiselleştirilmiş önizlemeyi kontrol eder. [frontend/personalization.py, satır 7](frontend/tests/personalization.py#L7) Kuyrukta saklanan konu ve metinleri alıcı bazında karşılaştırır. [database/personalization.php, satır 8](database/tests/personalization.php#L8) | Kişiselleştirme |
| **Fonksiyonel · Gönderim** — Asenkron kuyruk, kanal başına saniyede en fazla 100 mesaj. | Worker bekleyen işleri iki kanaldan alır. [send.php, satır 14–22](backend/send.php#L14-L22) Her kanalın saat kaydı kilitlenir ve iki deneme arasında en az 10 ms aranır. [Delivery.php, satır 54–71](backend/Delivery.php#L54-L71) | Onay sırasında teslimat yapılmadığını ve her kanalın gerçek sağlayıcı çağrıları arasında en az 10 ms bulunduğunu ölçer. [backend/queue.php, satır 7](backend/tests/queue.php#L7) Worker dururken iki işin beklediğini, başlatılınca tamamlandığını gözler. [frontend/queue.py, satır 10](frontend/tests/queue.py#L10) Bekleyen iş sayısını ve bir kanalın saat kilidinin diğer kanala etkisini kontrol eder. [database/queue.php, satır 7](database/tests/queue.php#L7) | Asenkron kuyruk ve kanal hızı |
| **Fonksiyonel · Gönderim** — Aynı kişiye aynı mesaj iki kez gitmez. Geçici hatalarda yeniden denenir. | Kampanya, kullanıcı ve kanal birleşimi tekildir. [03-delivery.sql, satır 19](database/init/03-delivery.sql#L19) Her iş için tek teslim kaydı tutulur. [03-delivery.sql, satır 27–32](database/init/03-delivery.sql#L27-L32) 429 veya 5xx için en çok dört deneme yapılır. [Delivery.php, satır 80–96](backend/Delivery.php#L80-L96) | 429 ve 503 için bekleme sürelerini, son durumu ve tekrar onayı sınar. [backend/retry.php, satır 14](backend/tests/retry.php#L14) Onay isteğini tekrarlar ve teslimat tablosunda iki satır bulunduğunu kontrol eder. [frontend/retry.py, satır 11](frontend/tests/retry.py#L11) Tekrarlı onay, geçici hata ve başarılı retry sonrası iş ve makbuz kayıtlarını kontrol eder. [database/retry.php, satır 8](database/tests/retry.php#L8) | Tekil teslimat ve yeniden deneme |
| **Fonksiyonel · Takip** — Canlı gönderim durumu, metrics ve health check endpoint’leri. | Dashboard kampanya olaylarına abone olur. [app.ts, satır 285–300](frontend/app.ts#L285-L300) Backend kampanyanın ilerleme sayaçlarını yayınlar. [web.php, satır 223–241](backend/web.php#L223-L241) Sağlık ve metrik uçları ayrıca sunulur. [web.php, satır 106–111](backend/web.php#L106-L111) | Sağlık yanıtı, kanal metrikleri ve son SSE olayını HTTP üzerinden kontrol eder. [backend/tracking.php, satır 7](backend/tests/tracking.php#L7) Onay sonrası yönlendirmeyi, canlı tamamlanmayı ve başarılı teslimat tablosunu sınar. [frontend/tracking.py, satır 9](frontend/tests/tracking.py#L9) API metriklerini bağımsız PostgreSQL toplamlarıyla karşılaştırır. [database/tracking.php, satır 9](database/tests/tracking.php#L9) | Canlı takip, metrics ve health |
| **AI · Doğrulama** — Claude’un çıktısı yapılandırılmış JSON olmalı ve backend’de kontrol edilmeli. | Yanıt şeması `segment`, `subject`, `message` gerektirir. [claude-response.schema.json, satır 4–11](backend/claude-response.schema.json#L4-L11) Opis yanıtı doğrular. [ResponseSchema.php, satır 12–22](backend/ResponseSchema.php#L12-L22) Backend uygun hatalarda Claude’dan düzeltme ister. [web.php, satır 159–188](backend/web.php#L159-L188) | Yerel Messages sunucusuyla araç girdisini, akışı, doğrulama geri bildirimini ve deneme sınırını sınar. [backend/structured.php, satır 16](backend/tests/structured.php#L16) Düzeltilen metni ve deneme sınırında onayın engellenmesini kontrol eder. [frontend/structured.py, satır 8](frontend/tests/structured.py#L8) Reddedilen önerinin kaydedilmediğini ve düzeltilen önerinin saklandığını doğrular. [database/structured.php, satır 7](database/tests/structured.php#L7) | Yapılandırılmış AI çıktısı |
| **AI · Test edilebilirlik** — Testler gerçek API anahtarı olmadan mock LLM ile çalışmalı. | Test sunucusu uygulamaya mock modeli sağlar. [router.php, satır 5–25](backend/tests/router.php#L5-L25) Claude istemcisinin sözleşme testi yerel bir HTTP sunucusu kullanır. [structured.php, satır 69–90](backend/tests/structured.php#L69-L90) | API anahtarı boşken Ankara brief’inden beklenen taslağı ister. [backend/mock.php, satır 5](backend/tests/mock.php#L5) Anahtarsız mock ortamında konu akışını, oluşturulan taslağı ve kitle sayısını gözler. [frontend/mock.py, satır 9](frontend/tests/mock.py#L9) | Anahtarsız mock LLM |
