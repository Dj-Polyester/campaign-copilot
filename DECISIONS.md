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
