# Teknik Kararlar

## Teknoloji kararları

### 2.1. Vue 3, TypeScript ve Vite

Vue.js case gereksinimiydi. TypeScript’i statik tip denetimi için seçtim. Böylece örneğin sayı bekleyen bir fonksiyona metin verirsem uygulamayı çalıştırmadan, geliştirme sırasında hatayı görebiliyorum. Projede sıkı tip denetimi açık. [tsconfig.json, satır 7](frontend/tsconfig.json#L7)

Vite, Vue ve uygulama kodunu tarayıcıya sunulacak dosyalara paketliyor. Şablonlar HTML içinde olduğu için Vue’nun şablon derleyicisini içeren sürümünü kullanıyorum. [vite.config.ts, satır 3–10](frontend/vite.config.ts#L3-L10) Docker önce tip kontrolünü ve derlemeyi çalıştırıp çıktıyı PHP imajına kopyalıyor. Böylece çalışma sırasında tek web servisi hem arayüzü hem API’yi sunuyor. [Dockerfile, satır 1–10](frontend/Dockerfile#L1-L10)

### 2.2. PHP ve PDO

Case backend için PHP veya Go’ya izin veriyordu. Birkaç bin sahte kullanıcı ve kanal başına saniyede 100 gönderim sınırı için Go’nun eşzamanlılık olanakları (örneğin groutine) seçimi belirlemedi. İlk tasarımda Laravel’in hazır kuyruk ve retry desteği teslim süresi açısından çekiciydi. Uygulamada onay ve kuyruğa ekleme aynı PostgreSQL işlemini paylaştığı için bu sınırı PHP ve PDO ile açıkça tanımlamayı seçtim. [web.php, satır 199–221](backend/web.php#L199-L221)

Bu tercihin maliyeti, iş seçimi, kilitleme ve yeniden deneme kurallarının bakımını projenin üstlenmesi. Bu kurallar tek bir yerde, worker’ın çağırdığı `Delivery::processOne` metodunda bulunuyor. [Delivery.php, satır 54–96](backend/Delivery.php#L54-L96)

### 2.3. PostgreSQL

Kullanıcı, ürün ve olay arasındaki ilişkiler baştan belli olduğu için ilişkisel bir veritabanı seçtim. Örneğin bir sepet olayının hangi kullanıcıya ve ürüne ait olduğunu iki yabancı anahtar güvenceye alıyor. [01-schema.sql, satır 36–40](database/init/01-schema.sql#L36-L40)

SQLite kurulumu sadeleştirebilirdi, ancak web servisi kuyruğa yazarken worker da işlerin durumunu güncelliyor. PostgreSQL’in satır kilitleri, hangi işlemlerin birbirini beklemesi gerektiğini kanal ve iş düzeyinde belirlememe olanak verdi. [Delivery.php, satır 56–71](backend/Delivery.php#L56-L71) MySQL de ilişkisel modele uygundu. İkisi arasındaki seçimde önceki PostgreSQL deneyimim etkili oldu.

### 2.4. PostgreSQL tabanlı kuyruk

Kampanya oluşturma ve izinli alıcılar için gönderim işi açma aynı işlemde tamamlanmalı. İşleri PostgreSQL’de tutunca kampanyayı ve işleri tek SQL ifadesinde yazabiliyorum. [Delivery.php, satır 20–46](backend/Delivery.php#L20-L46) Böylece onay sırasında hata olursa yarısı kuyruğa alınmış bir kampanya kalmıyor. [web.php, satır 205–221](backend/web.php#L205-L221)

Redis veya RabbitMQ kullansaydım veritabanındaki onay ile ayrı servise iş bırakmayı ayrıca koordine etmem gerekecekti. PostgreSQL kuyruğunun karşılığında worker’ın boşken de veritabanını sorgulamasını kabul ettim. Her iki kanalda da iş bulamayınca worker 10 milisaniye bekliyor. [send.php, satır 14–22](backend/send.php#L14-L22) Kanal hızını ise ayrı bir kontrol belirliyor. Worker kanalın saat kaydını kilitliyor ve önceki denemeden en az 10 milisaniye geçmişse yeni iş alıyor. [Delivery.php, satır 58–69](backend/Delivery.php#L58-L69)

### 2.5. Claude API ve backend doğrulaması

Claude kullanımı case gereksinimiydi. Segmenti ve metinleri aynı brief’e bağlı tek bir öneri olarak almak için Messages API’ye kampanya şemasını araç tanımı olarak gönderiyorum. Model adı ortam ayarından okunuyor. [ClaudeClient.php, satır 29–54](backend/ClaudeClient.php#L29-L54)

Modelin önerisi ancak backend doğrulamasından ve kitle hesabından geçince taslak olarak kaydediliyor. [web.php, satır 166–175](backend/web.php#L166-L175) [web.php, satır 190–198](backend/web.php#L190-L198) Düzeltilebilir bir hatada reddedilen çıktı ve hata nedeni modele geri gönderiliyor, geri bildirim konsola yazılıyor. [web.php, satır 176–187](backend/web.php#L176-L187) Her düzeltme yeni bir API çağrısı gerektirdiği için toplam deneme sayısı `CLAUDE_DRAFT_MAX_ATTEMPTS` ile sınırlı. [web.php, satır 157–164](backend/web.php#L157-L164) Testlerde aynı doğrulama yolunu anahtarsız ve tekrarlanabilir girdilerle çalıştırmak için modelin yerini test router’ındaki mock alıyor. [router.php, satır 3–19](backend/tests/router.php#L3-L19)

### 2.6. HTTP ve Server-Sent Events (SSE)

Taslak onayı tek bir kullanıcı işlemi olduğu için bir HTTP POST isteğiyle tamamlanıyor. [web.php, satır 199–222](backend/web.php#L199-L222) Taslak üretiminde ise pazarlamacının tüm yanıtı beklemeden konu ve mesajı okuyabilmesi gerekiyor. Bu nedenle POST yanıtını açık tutup kitle ve içerik parçalarını SSE olayları olarak gönderiyorum. [web.php, satır 134–156](backend/web.php#L134-L156)

Gönderim ekranında da veri tek yönde aktığı için WebSocket’in çift yönlü bağlantısına ihtiyaç duymadım. Tarayıcı kampanyanın olay adresini `EventSource` ile dinliyor. [app.ts, satır 288–299](frontend/app.ts#L288-L299) Backend ise gönderim sayılarını PostgreSQL’den periyodik olarak okuyup aynı bağlantıya yazıyor. [web.php, satır 232–239](backend/web.php#L232-L239)

### 2.7. Docker Compose ve Make

Tek komutla kurulum case gereksinimiydi. Compose, PostgreSQL’in ilk kurulumunda şema ve seed dosyalarını kullanacağı dizini bağlıyor. [compose.yaml, satır 3–14](compose.yaml#L3-L14) Web servisi ve worker aynı PHP imajını temel alıyor, ayrı süreçlerde çalışıyor. [compose.yaml, satır 20–34](compose.yaml#L20-L34) Testler için ortak giriş noktası `make test`. Makefile çalıştırma işini test raporunu da üreten Python betiğine devrediyor. [Makefile, satır 1–6](Makefile#L1-L6)

### 2.8. Claude’un kampanya çıktısı ve segment sorgu dili

Claude’un bir brief için hedef kitleyi ve gönderilecek metni birlikte önermesini istedim. Bu yüzden yanıtı üç zorunlu alan içeren tek bir JSON nesnesi olarak tanımladım. [claude-response.schema.json, satır 4–11](backend/claude-response.schema.json#L4-L11)

PHP’de doğrulama için Opis’i seçtim çünkü kampanya yanıtını ve içindeki segmenti mevcut JSON şemalarıyla tek çağrıda kontrol edebiliyorum. Böylece şemadaki her kural için ayrı PHP kodu yazmam gerekmiyor. [ResponseSchema.php, satır 12–21](backend/ResponseSchema.php#L12-L21)

| Alan | Kampanyadaki karşılığı |
|---|---|
| `segment` | Kampanyaya hangi kullanıcıların dahil olacağını belirleyen JSON sorgusu. [claude-response.schema.json, satır 6](backend/claude-response.schema.json#L6) |
| `subject` | En fazla 80 karakterlik e-posta konusu. [claude-response.schema.json, satır 7](backend/claude-response.schema.json#L7) |
| `message` | SMS ve e-postada kullanılan ortak mesaj şablonu. Uzunluğu 1–160 karakter. [claude-response.schema.json, satır 8](backend/claude-response.schema.json#L8) |

#### Segmentin sorgu dili

Amacım, az sayıda terimi bir araya getirerek karmaşık kampanya koşullarını ifade edebilen, okunması ve hata ayıklaması kolay bir sorgu dili tasarlamaktı. JSON’un yapısını tasarlarken SQL sözdizimine olabildiğince sadık kaldım. Örneğin bir alt sorgunun `select`, `from` ve `where` bölümleri JSON’da da açıkça görülüyor. [segment-query.schema.json, satır 406–438](backend/segment-query.schema.json#L406-L438) Böylece beklenmedik bir sonuç aldığımda Claude’un ürettiği JSON ile PostgreSQL’de çalıştırılan SQL’i yan yana okuyup hatanın hangi koşuldan kaynaklandığını izleyebiliyorum.

Bu sorgu dilini kampanyanın hedeflediği kullanıcıları bulmak için tasarladım. Bu yüzden her dış sorgunun temeli `SELECT users.id, users.first_name, users.last_name, users.phone, users.email, users.sms_consent, users.email_consent FROM users`. [segment-query.schema.json, satır 493–499](backend/segment-query.schema.json#L493-L499) Kampanyaya göre değişen kısım, hangi kullanıcıların bu sonuca gireceği. Örneğin satın alma koşulunu değerlendirirken olay ve ürün tablolarına başvurabiliyorum. [segment-query.schema.json, satır 8–19](backend/segment-query.schema.json#L8-L19) Sonuçta yine koşulu sağlayan kullanıcıların kimliklerini, adlarını, soyadlarını, telefon numaralarını, e-posta adreslerini ve her kanal için izin durumunu döndürüyorum.

Her yeni kampanya senaryosu için ayrı bir filtre tanımlamak yerine, ilişkisel cebirdeki seçim, izdüşüm ve birleştirme işlemlerini temel aldım. Bunlara sayma, metin eşleme ve sıralamayı ekledim. Aşağıdaki **14 terim**, sabit kullanıcı çıktısı üzerinde segmenti tanımlamak için kullandığım işlemler. Bu sayımda her karşılaştırma operatörünü ayrı ele aldım. JSON’da `on` birleştirme koşulunu, `query` alt sorguyu, `column`, `op` ve `value` ise karşılaştırmanın parçalarını gösteriyor.

| Terim | Görevi |
|---|---|
| `where` | Bir satırın sonuca girmesi için sağlaması gereken koşulu belirtir. [segment-query.schema.json, satır 438](backend/segment-query.schema.json#L438) |
| `join` | Örneğin bir kullanıcı olayını ilgili ürüne bağlar. Eşleşme kuralı `on` içinde yazılır. [segment-query.schema.json, satır 427–435](backend/segment-query.schema.json#L427-L435) |
| `=` | İki değerin eşitliğini sınar. [segment-query.schema.json, satır 93–97](backend/segment-query.schema.json#L93-L97) |
| `<` | Soldaki değerin sağdakinden küçük olup olmadığını sınar. [segment-query.schema.json, satır 93–97](backend/segment-query.schema.json#L93-L97) |
| `>` | Soldaki değerin sağdakinden büyük olup olmadığını sınar. [segment-query.schema.json, satır 93–97](backend/segment-query.schema.json#L93-L97) |
| `ilike` | Metni büyük/küçük harf ayrımı gözetmeden bir desenle eşleştirir. [segment-query.schema.json, satır 93–103](backend/segment-query.schema.json#L93-L103) |
| `and` | Alt koşulların tümünün sağlanmasını ister. [segment-query.schema.json, satır 168–171](backend/segment-query.schema.json#L168-L171) |
| `or` | Alt koşullardan en az birinin sağlanmasını ister. [segment-query.schema.json, satır 168–171](backend/segment-query.schema.json#L168-L171) |
| `not` | Bir koşulun mantıksal tersini alır. [segment-query.schema.json, satır 168–171](backend/segment-query.schema.json#L168-L171) |
| `as` | İç sorgunun seçtiği sütuna veya sayım sonucuna ad verir. İç sorgunun sıralamasında bu ad kullanılabilir. Dış sorgudaki yedi çıktı adı sabittir. [segment-query.schema.json, satır 416–420](backend/segment-query.schema.json#L416-L420) |
| `count` | Kaynağındaki satırları sayar. `from` içinde başka bir sorgu verildiğinde o sorgunun sıralama, tekilleştirme ve limit sonrası ürettiği satırları sayar. [segment-query.schema.json, satır 190–205](backend/segment-query.schema.json#L190-L205) |
| `distinct` | Sonuçtaki yinelenen satırları tekilleştirir. [segment-query.schema.json, satır 425–426](backend/segment-query.schema.json#L425-L426) Sayım içinde kullanıldığında seçilen sütunun birbirinden farklı ve NULL olmayan değerlerini sayar. [segment-query.schema.json, satır 198–202](backend/segment-query.schema.json#L198-L202) |
| `order` | Sonucu verilen sütunlara göre artan veya azalan sıraya dizer. [segment-query.schema.json, satır 439–448](backend/segment-query.schema.json#L439-L448) |
| `limit` | Sıralanmış sonuçtan en fazla kaç satır döneceğini belirler. [segment-query.schema.json, satır 449–468](backend/segment-query.schema.json#L449-L468) |

#### Örnek brief, Claude’un tam JSON çıktısı ve karşılık gelen SQL

Brief: İstanbul’da yaşayan ve bugüne kadar en az üç farklı ürün satın almış müşterileri yeni sezon ürünlerimizi keşfetmeye davet et. SMS ve e-posta için kısa, samimi bir mesaj yaz.

Bu brief için Claude’dan beklenen tam kampanya çıktısı aşağıdaki gibidir.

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

Backend’in `segment` alanından ürettiği sorgunun SQL karşılığı aşağıdadır.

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

### 2.9. Teslimatın yeniden denenmesi

Mock sağlayıcının 429 veya 5xx yanıtı geçici olabileceği için worker aynı işi sırasıyla 1, 2 ve 4 saniye sonra yeniden deneyebiliyor. Dördüncü başarısız denemede iş `failed` durumuna geçiyor. Böylece geçici bir kesinti alıcıyı hemen gönderim dışında bırakmıyor ve kalıcı hata sonsuz bir döngü oluşturmuyor. [Delivery.php, satır 78–96](backend/Delivery.php#L78-L96)

Aynı kampanyada bir alıcı ve kanal için ikinci bir iş açılmasını veritabanındaki benzersizlik kısıtı önlüyor. [03-delivery.sql, satır 9–20](database/init/03-delivery.sql#L9-L20) Mock sağlayıcı başarılı teslimatı iş kimliğiyle kaydediyor. [Delivery.php, satır 115–129](backend/Delivery.php#L115-L129) Worker bu kaydı ve işin son durumunu aynı işlemde tamamladığı için süreç yarıda kesilirse ikisi birlikte geri alınıyor. [Delivery.php, satır 78–101](backend/Delivery.php#L78-L101)

### 2.10. Pazarlamacının ekranları

Kampanya stüdyosu case gereksinimlerindeki gibi implement edilmiştir. Ek kararlar aşağıdadır.

**Gönderimler.** Onay başarılı olduğunda yeni kampanyayı seçip kullanıcıyı Gönderimler sekmesine yönlendiriyorum. Böylece pazarlamacı başlattığı gönderimi listede aramadan canlı izleyebiliyor. [app.ts, satır 266–281](frontend/app.ts#L266-L281) Kullanıcı isterse geçmişteki gönderimlere ayrıca kendisi bakabilir. Kanal sayaçları bekleyen, teslim edilen, atlanan ve hatalı işleri gösteriyor. [index.html, satır 117–133](frontend/index.html#L117-L133) “Mesaj gönderilen kullanıcılar” tablosuna ise yalnızca mock sağlayıcıya başarıyla teslim edilen işler giriyor. [web.php, satır 125–130](backend/web.php#L125-L130)

**Tablolar.** Kullanıcıları, ürünleri, kullanıcı olaylarını ve kampanyaları incelemek için ayrı bir sekme ekledim. Dört tabloyu alt alta gösteriyorum. [index.html, satır 150–154](frontend/index.html#L150-L154) Tablo ve sütun başlıkları Türkçe, hücrelerdeki değerler veritabanında kayıtlı olduğu biçimde gösteriliyor. [app.ts, satır 72–89](frontend/app.ts#L72-L89) [index.html, satır 160–175](frontend/index.html#L160-L175)

### 2.11. Test stratejisi

Aşağıda kendi tasarladığım testleri açıklıyorum. Ayrıca her bir case gereksinimi için kodlama asistanıma birim testleri yazdırdım.

**1. Segment kabul edilmeli mi?** Test önce geçerli mi yoksa geçersiz mi bir segment üreteceğini seçer. Böylece `compileSelect()` çağrılmadan önce beklenen karar bellidir: geçerli segment için `accepted`, geçersiz segment için şema veya JSON sözdizimi hatası. [random-delivery.php, satır 81–89](backend/tests/random-delivery.php#L81-L89) Sonra test `compileSelect()` çağrısını yapar. Çağrı SQL ve parametre döndürürse gerçekleşen karar `accepted` olur. Bir hata dönerse test hata türünü kaydeder. Beklenen ve asıl sonuç eşleşirse kontrol geçer. Örneğin şema hatası beklenen bir segment gerçekten şema hatasıyla reddedilirse bu kontrol geçer. [random-delivery.php, satır 90–101](backend/tests/random-delivery.php#L90-L101)

**2. Kabul edilen segment doğru kullanıcıları seçiyor mu?** Beklenen kullanıcı satırlarını PHP’de yazdığım `SegmentReference::evaluate()` hesaplar. [random-delivery.php, satır 103–104](backend/tests/random-delivery.php#L103-L104) Gerçek kullanıcı satırlarını ise PostgreSQL döndürür: test, `compileSelect()` tarafından üretilen SQL’i parametreleriyle çalıştırır ve sonuçları okur. [random-delivery.php, satır 105–112](backend/tests/random-delivery.php#L105-L112) Test iki tablonun bütün satırlarını karşılaştırır. Aynı sayıda ama farklı kullanıcılar dönmüşse kontrol başarısız olur. Satırlar eşleşirse `random-queries.json` dosyasındaki `segment rows` kaydında yalnızca iki satır sayısı tutulur. [random-delivery.php, satır 112–119](backend/tests/random-delivery.php#L112-L119)

**Claude’un çıktısı şemaya uyuyor mu ve sorgu brief’teki kitleyi seçiyor mu?** Önce `make validate-claude-results` çalıştırıyorum. Betik, her özgün Claude çıktısını Opis ile kampanya ve segment şemalarına göre doğrulayıp ilk `passed` değerini yazıyor. [validate-claude-results.php, satır 11–26](backend/tests/validate-claude-results.php#L11-L26) Ardından oluşan dosyada yalnızca `passed: true` olan kayıtları kodlama asistanım inceliyor ve her sorguyu brief’iyle yan yana okuyor. Sorgu istenen kitleyi seçiyorsa `true` değerini koruyor, farklı bir kitle seçiyorsa `false` yapıyor. [claude-results.json](backend/tests/output/claude-results.json) `make test` bu son kararları sayıp geçen örnek sayısını ve başarısız indeksleri raporluyor. [claude-briefs.php, satır 9–21](backend/tests/claude-briefs.php#L9-L21)

**Uygulama aynı koşullarda tekrar sınanabiliyor mu?** Tarayıcı testlerinde mock model kullanarak geçerli yanıtı, geçersiz yanıtı ve geri bildirimle düzeltilen taslağı API anahtarı olmadan üretebiliyorum. [router.php, satır 3–22](backend/tests/router.php#L3-L22) Her gereksinimi gözlenebildiği katmanlarda ayrı bir dosyayla sınayıp sonucu backend, frontend veya veritabanı testine kadar izleyebiliyorum. [run.py, satır 83–96](tests/run.py#L83-L96)
