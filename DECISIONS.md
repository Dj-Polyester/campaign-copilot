# Teknik Kararlar

Projenin mevcut ölçeğinde performans belirleyici bir seçim kriteri değildir. Projeyi daha da karmaşıklaştırmamak adına event streaming mekanizmaları (Örneğin Kafka) tercih edilmemiştir. 

## 1. Önerilen Teknoloji Seti

### 2.1. Vue.js 3 + TypeScript + Vite

**Tercih nedeni:** 
Vue.js case gereksinimi olduğu için seçildi. 

JavaScript ile daha az kod yazılabilir, ancak tip hatalarını erken tespit etmek zorlaşır. TypeScript, static typing özelliği sayesinde tip hatalarını geliştirme sırasında yakalamaya yardımcı olur.

Kısıtlı süremiz olduğu ve orta ölçekli bir proje geliştirdiğimiz için build aracı kullanmaya karar verdim. Vite'i tercih ettim ve neden aşağıdaki diğer alternatifleri seçmediğimi yazdım.

Webpack: Geniş eklenti ekosistemine ve kapsamlı özelleştirme seçeneklerine sahip. Ancak bizim projemizde bu seviyede özelleştirmeye ihtiyaç yok. Ek yapılandırma geliştirme süremizi artırabilir.

Parcel: Minimum yapılandırma yaklaşımıyla Vite'a güçlü bir alternatif. Ancak Vue'nun resmi proje oluşturma aracı ve Vitest ile Vite daha bütünleşik bir geliştirme ortamı sağlıyor.

Rsbuild: Performans odaklı ve modern bir alternatif. Vue ve TypeScript desteği de bulunuyor. Ancak bizim uygulamamız için build performansı kritik bir problem değil. 

Vue CLI: Webpack tabanlı bir araç seti. Bakım modunda olduğu için sıfırdan geliştirilecek bir projede tercih etmiyoruz.

### 2.2. PHP+Laravel

Laravel; kuyruk yönetimi, retry, rate limiting, veri doğrulama, ORM ve migration gibi projenin ihtiyaç duyduğu birçok özelliği hazır olarak sunmaktadır. Bu sayede altyapı geliştirmeye daha az zaman ayırarak projenin temel iş mantığına, AI entegrasyonuna ve kritik senaryoların test edilmesine odaklanabiliriz. Yedi günlük teslim süresi göz önünde bulundurulduğunda Laravel, geliştirme kolaylığı ve zaman yönetimi açısından daha uygun görülmüştür.

Go; yerleşik goroutine desteği, statik tip sistemi, düşük kaynak tüketimi potansiyeli ve eşzamanlı işlemler üzerinde daha doğrudan kontrol sağlaması açısından güçlü bir alternatiftir. Harici benchmark sonuçları da Go'nun performans potansiyelini desteklemektedir. Ancak Go ile kuyruk, retry ve rate limiting gibi mekanizmaların geliştirilmesi veya ek kütüphanelerle sağlanması daha fazla geliştirme ve bakım sorumluluğu oluşturabilir.

Case kapsamında birkaç bin kullanıcıdan oluşan test veri setinin bulunması ve kanal başına saniyede en fazla 100 mesaj gönderim sınırının bulunması nedeniyle Go'nun sunduğu ek performans potansiyeli bu aşamada kritik bir ihtiyaç olarak değerlendirilmemiştir. Laravel tercih edilerek performans ve düşük seviyeli kontrol yerine geliştirme kolaylığı, hazır altyapı mekanizmaları ve teslim süresi önceliklendirilmiştir.

### 2.3. PostgreSQL

SQLite'ın en önemli avantajı ayrı bir veritabanı sunucusu gerektirmemesidir. Veriler tek bir dosyada saklanır. Ancak SQLite aynı anda yalnızca bir yazma işleminin gerçekleştirilmesine izin verir. MySQL benzer özellikler sunan güçlü bir ilişkisel veritabanı alternatifidir. Daha aşina olduğum için PostgreSQL tercih ettim  MongoDB esnek doküman yapısı ve kolay veri modelleme avantajları sunmaktadır ama veri şemamız belli olduğu için ve Laravel entegrasyonu olduğu için PostgreSQL daha avantajlı.

### 2.4. PostgreSQL tabanlı kuyruk

PostgreSQL tercihinde worker'ların polling ile görev sorgulaması ve kuyruk işlemlerinin veritabanına getireceği ek yük kabul edilmiştir. PostgreSQL'i halihazırda veritabanı olarak kullandığımız ve Laravel'in kuyruk yönetimi, worker, retry ve görev kurtarma mekanizmalarını hazır olarak sunduğu için ayrı bir kuyruk servisine ihtiyaç duymadık. Ayrıca kampanya onayı ve gönderim görevlerinin aynı transaction içerisinde kaydedilebilmesi veri tutarlılığı açısından avantaj sağlamaktadır. Aşağıda alternatiflerin avantajları ve neden tercih edilmediklerini belirttim.

Redis: Bellek ağırlıklı çalışması düşük gecikmeli kuyruk işlemleri sağlar. Blocking Pull mekanizması sayesinde worker'ların sürekli sorgulama yapma (polling) ihtiyacını azaltabilir. Ancak ek servis ve veri kalıcılığı yönetimi gerektirir.

RabbitMQ: Mesaj yönlendirme, ACK/NACK, prefetch ve Push tabanlı görev teslimi gibi gelişmiş mesajlaşma mekanizmaları sunar. Ancak projemizde bu seviyede gelişmiş mesaj yönlendirme ihtiyacı bulunmamaktadır. Ayrıca ek broker servisi ve Laravel entegrasyonu gerektirir.

### 2.5. Claude API

Claude kullanımı case gereksinimidir. 

### 2.6. REST API + SSE

REST API'da client bir istek gönderir, backend işlemi gerçekleştirir, cevap döndürür ve isteği tamamlar. SSE'de ise client sunucuya bir HTTP isteği gönderir. Sunucu cevabı tamamlayıp kapatmak yerine bağlantıyı açık tutar ve yeni veriler gönderir. Kampanya oluşturma, düzenleme ve onay için REST yeterlidir. Mesaj akışı ve dashboard güncellemeleri ağırlıklı olarak sunucudan tarayıcıya akar ve bu işlemler bağlantı kapatılmadan yürütüldüğü için SSE uygundur, yani HTTP polling yapmıyoruz. Uygulamada sürekli çift yönlü iletişim gereksinimi bulunmadığından WebSocket tercih edilmemiştir.

### 2.7. Docker Compose + Makefile

Docker Compose ve make test case gereksinimleridir.

### 2.8. Kampanya segmentleri için JSON sorgu dili

Case gereği, doğal dille verilen kampanya tanımından üretilen sorgunun JSON biçiminde olması gerekiyor. Amacım, az sayıda terimi bir araya getirerek karmaşık kampanya koşullarını ifade edebilen, okunması ve hata ayıklaması kolay bir sorgu dili tasarlamaktı. JSON’un yapısını tasarlarken SQL sözdizimine olabildiğince sadık kaldım. Örneğin bir alt sorgunun `select`, `from` ve `where` bölümleri JSON’da da açıkça görülüyor. Böylece beklenmedik bir sonuç aldığımda Claude’un ürettiği JSON ile PostgreSQL’de çalıştırılan SQL’i yan yana okuyup hatanın hangi koşuldan kaynaklandığını izleyebiliyorum.

Bu sorgu dilini kampanyanın hedeflediği kullanıcıları bulmak için tasarladım. Bu yüzden her dış sorgunun temeli `SELECT users.phone, users.email, users.sms_consent, users.email_consent, users.id FROM users`. Kampanyaya göre değişen kısım, hangi kullanıcıların bu sonuca gireceği. Örneğin satın alma koşulunu değerlendirirken olay ve ürün tablolarına başvurabiliyorum. Sonuçta yine koşulu sağlayan kullanıcıların kimliklerini, telefon numaralarını, e-posta adreslerini ve her kanal için izin durumunu döndürüyorum.

Her yeni kampanya senaryosu için ayrı bir filtre tanımlamak yerine, ilişkisel cebirdeki seçim, izdüşüm, birleştirme ve yeniden adlandırma işlemlerini temel aldım. Bunlara sayma, metin eşleme ve sıralamayı ekledim. Aşağıdaki **14 terim**, sabit kullanıcı çıktısı üzerinde segmenti tanımlamak için kullandığım işlemler. Bu sayımda her karşılaştırma operatörünü ayrı ele aldım. JSON’da `on` birleştirme koşulunu, `query` alt sorguyu, `column`, `op` ve `value` ise karşılaştırmanın parçalarını gösteriyor.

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
| `count` | İlişkili alt sorguda koşulu sağlayan satırları sayar. |
| `distinct` | Sonuçtaki yinelenen satırları tekilleştirir. Sayım içinde kullanıldığında seçilen sütunun birbirinden farklı ve NULL olmayan değerlerini sayar. |
| `as` | Bir çıktı sütununa ad verir. |
| `order` | Sonucu verilen sütunlara göre artan veya azalan sıraya dizer. |
| `limit` | Sıralanmış sonuçtan en fazla kaç satır döneceğini belirler. |

"İstanbul’da yaşayan ve en az üç farklı ürün satın almış kullanıcıların kimliklerini, telefon numaralarını ve e-posta adreslerini listele." brief'inin SQL ve bizim sorgu dilimizde karşılığı:
```
SELECT u.phone, u.email
FROM users AS u
WHERE u.city = 'İstanbul'
  AND (
      SELECT COUNT(DISTINCT e.product_id)
      FROM user_events AS e
      WHERE e.user_id = u.id
        AND e.event_type = 'purchase_completed'
  ) > 2;

{
  "select": ["users.phone", "users.email", "users.sms_consent", "users.email_consent", "users.id"],
  "from": "users",
  "where": {
    "and": [
      {
        "column": "users.city",
        "op": "=",
        "value": "İstanbul"
      },
      {
        "query": {
          "select": {
            "count": { "distinct": "user_events.product_id" }
          },
          "from": "user_events",
          "where": {
            "and": [
              {
                "column": "user_events.user_id",
                "op": "=",
                "value": { "column": "users.id" }
              },
              {
                "column": "user_events.event_type",
                "op": "=",
                "value": "purchase_completed"
              }
            ]
          }
        },
        "op": ">",
        "value": 2
      }
    ]
  }
}
```

#### Sorgu dilini nasıl test ettim?

Aynı operatör bir sorguda birden fazla kez kullanılabildiği ve koşullar iç içe yazılabildiği için olası her sorguya karşılık elle bir test yazmam mümkün değildi. Bu yüzden küçük ve bilinen bir veri kümesi üzerinde, her çalıştırmada belirlediğim sayıda rastgele sorgu üreten bir test yazdırdım. Üretici tablo ve sütunları şemadan seçiyor, koşulları en fazla iki seviye derinliğe kadar dallandırıyor. Varsayılan olarak 200 sorgu üretiyor. Denemek istediğim sorgu sayısını `CASES` ile değiştirebiliyorum.

Her sorgunun beklenen sonucunu PHP’deki referans yorumlayıcıyla (SegmentReference) test kayıtları üzerinden hesaplıyorum. Ardından aynı JSON’u derleyiciyle (SelectQuery) SQL’e çevirip PostgreSQL’de çalıştırıyorum. İki sonuçta da aynı iletişim bilgileri ve kanal izinlerini içeren satırların aynı sayıda bulunmasını bekliyorum. Sorguda sıralama varsa satırların sırasını da karşılaştırıyorum. Bir fark çıktığında ilgili JSON’u inceleyip aynı `SEED` değeriyle hatayı yeniden üretebiliyorum. Bunların hepsi random-query.php test dosyasında bulunmakta.

Oluşturulan sorgular `backend/tests/output/random-queries.json` dosyasına vaka numarası ("1", "2", …) anahtar olacak şekilde girintili bir JSON nesnesi olarak kaydediliyor. Her vakada `JSON Query` ile birlikte derlenen SQL metnini (`SQL`) ve yer tutuculara sırayla bağlanan değerleri (`params`) de kaydediyorum. Böylece SQL’in JSON sorgusunu doğru yansıtıp yansıtmadığını ve her `?` yerine hangi değerin bağlandığını elle kontrol edebiliyorum.
