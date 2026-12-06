# প্যানেল সেপারেশন ডিপ্লয়মেন্ট রানবুক (Level 1)

এই রানবুকে একই রিপোজিটরি এবং একই Docker কন্টেইনারে `jinishpotro.store` (স্টোরফ্রন্ট), `admin.jinishpotro.store` (অ্যাডমিন প্যানেল) এবং সংরক্ষিত `vendor.jinishpotro.store` (ভেন্ডর পোর্টাল স্কেলেটন) সাবডোমেইনে আলাদা করার সম্পূর্ণ নির্দেশনা দেওয়া হলো।

---

## ১. প্রয়োজনীয় DNS রেকর্ড

প্রোডাকশন সার্ভারের পাবলিক IPv4 ঠিকানায় নিচের সবকটি `A` রেকর্ড পয়েন্ট করুন এবং ডিপ্লয়ের আগে প্রোপাগেশন যাচাই করুন:

| Host / Subdomain | Type | Value | উদ্দেশ্য |
|---|---|---|---|
| `jinishpotro.store` | `A` | `<SERVER_PUBLIC_IP>` | পাবলিক স্টোরফ্রন্ট |
| `www.jinishpotro.store` | `A` | `<SERVER_PUBLIC_IP>` | স্টোরফ্রন্ট Alias |
| `admin.jinishpotro.store` | `A` | `<SERVER_PUBLIC_IP>` | অ্যাডমিন কন্ট্রোল প্যানেল |
| `vendor.jinishpotro.store` | `A` | `<SERVER_PUBLIC_IP>` | সংরক্ষিত ভেন্ডর পোর্টাল (ঐচ্ছিক) |

DNS যাচাই কমান্ড:
```bash
dig +short jinishpotro.store A
dig +short www.jinishpotro.store A
dig +short admin.jinishpotro.store A
dig +short vendor.jinishpotro.store A
```

---

## ২. SSL সার্টিফিকেট এক্সপ্যানশন (Certbot)

সাইটে `Strict-Transport-Security: max-age=31536000; includeSubDomains` চালু থাকায় প্রতিটি সক্রিয় সাবডোমেইনের জন্য বৈধ HTTPS সার্টিফিকেট থাকা বাধ্যতামূলক।

সঠিক কমান্ড দেখতে চালাতে পারেন:
```bash
SSL_EXTRA_DOMAINS=admin.jinishpotro.store,vendor.jinishpotro.store ./bin/setup-ssl.sh
```

বিদ্যমান সার্টিফিকেট expand করার কমান্ড (প্রোডাকশন হোস্টে):
```bash
docker compose stop app
sudo certbot certonly --standalone --expand \
  -d jinishpotro.store \
  -d www.jinishpotro.store \
  -d admin.jinishpotro.store \
  -d vendor.jinishpotro.store \
  --email admin@jinishpotro.store \
  --agree-tos --no-eff-email
docker compose start app
```

---

## ৩. `.env` কনফিগারেশন কী ও উদাহরণ

সব প্যানেল সেপারেশন ফিচার কেবল `.env` দ্বারা নিয়ন্ত্রিত। `ADMIN_HOST` খালি থাকলে অ্যাপ লিগ্যাসি মোডে চলে।

| `.env` Key | উদাহরণ মান (Level 1) | লিগ্যাসি / রোলব্যাক মান | বিবরণ |
|---|---|---|---|
| `SITE_URL` | `https://jinishpotro.store` | `https://jinishpotro.store` | স্টোরফ্রন্টের মূল URL (অপরিবর্তিত) |
| `ADMIN_HOST` | `admin.jinishpotro.store` | *(খালি)* | অ্যাডমিন সাবডোমেইন; খালি রাখলে লিগ্যাসি মোড |
| `ADMIN_URL` | `https://admin.jinishpotro.store/admin/` | *(খালি)* | অ্যাডমিনের অ্যাবসোলিউট বেস URL |
| `ADMIN_REDIRECT_ENABLED` | `true` | `true` | `jinishpotro.store/admin/*` থেকে অ্যাডমিন হোস্টে 302 রিডাইরেক্ট |
| `ADMIN_ALLOWED_IPS` | *(খালি বা CIDR লিস্ট)* | *(খালি)* | অ্যাডমিন হোস্টে IP/CIDR সীমাবদ্ধতা (উদা: `203.0.113.10,10.0.0.0/8`) |
| `VENDOR_HOST` | `vendor.jinishpotro.store` | *(খালি)* | সংরক্ষিত ভেন্ডর সাবডোমেইন |
| `VENDOR_URL` | `https://vendor.jinishpotro.store/seller/` | *(খালি)* | সংরক্ষিত ভেন্ডর বেস URL |
| `SESSION_NAME_SHOP` | *(খালি)* | *(খালি)* | খালি থাকলে PHP ডিফল্ট কুকি (`PHPSESSID`) অক্ষত থাকে |
| `SESSION_NAME_ADMIN` | `jp_admin` | *(খালি)* | অ্যাডমিন প্যানেলের সেশন কুকি নাম |
| `SESSION_NAME_VENDOR` | `jp_vendor` | *(খালি)* | ভেন্ডর প্যানেলের সেশন কুকি নাম |

---

## ৪. ডিপ্লয়মেন্ট ক্রম (সার্ভার)

১. **ডাটাবেস ব্যাকআপ নিন (বাধ্যতামূলক):**
```bash
docker compose exec db mysqldump -u root -p"$MYSQL_ROOT_PASSWORD" php_admin_panel > backup_before_panel_sep_$(date +%Y%m%d_%H%M).sql
```
২. **DNS রেকর্ড ও SSL সার্টিফিকেট প্রস্তুত করুন** (ধাপ ১ ও ২)।
৩. **কোড আপডেট এবং ইমেজ বিল্ড করুন:**
```bash
git pull origin main
docker compose build app
```
৪. **প্রয়োজনে ইমেইল টেমপ্লেট অডিট করুন (রিড-অনলি):**
```bash
docker compose exec app php bin/audit-email-templates.php
```
৫. **`.env` ফাইলে নতুন কীগুলো যোগ করুন** (ধাপ ৩ অনুযায়ী) এবং কন্টেইনার রিস্টার্ট করুন:
```bash
docker compose up -d app
```
৬. **প্রয়োজন হলে CLI দিয়ে অ্যাডমিন অ্যাকাউন্ট তৈরি বা রিসেট করুন:**
```bash
docker compose exec app php bin/create-admin.php
```

---

## ৫. ব্যবহারকারী ও অ্যাডমিনের অভিজ্ঞতা

- **স্টোরফ্রন্ট গ্রাহক:** কোনো পরিবর্তন অনুভব করবেন না। গ্রাহকের কার্ট, লগইন সেশন (`PHPSESSID`) এবং `customer_remember` কুকি সম্পূর্ণ অক্ষত থাকবে।
- **অ্যাডমিন ব্যবহারকারী:** কেবল প্রথমবার নতুন সাবডোমেইন `https://admin.jinishpotro.store/admin/login.php`-তে একবার লগইন করতে হবে (কারণ অ্যাডমিন সেশন কুকি `jp_admin` আলাদা হোস্ট-অনলি কুকিতে চলে) এবং ব্রাউজার বুকমার্ক আপডেট করতে হবে। পুরোনো `/admin/...` লিংকে গেলে স্বয়ংক্রিয়ভাবে নতুন সাবডোমেইনে রিডাইরেক্ট হবে।

---

## ৬. যাচাইকরণ কমান্ড (Verification)

ডিপ্লয় শেষ হলে সার্ভার থেকেই নিচের কমান্ডগুলো চালিয়ে সব হোস্ট ও কুকি যাচাই করুন:

```bash
# Apache কনফিগারেশন সিনট্যাক্স যাচাই
docker compose exec app bash -c '. /etc/apache2/envvars && apache2ctl -t'

# প্যানেল ভেরিফিকেশন স্ক্রিপ্ট (কুকি ভ্যালু প্রিন্ট না করে স্ট্যাটাস ও হেডার পরীক্ষা)
./bin/verify-panels.sh jinishpotro.store admin.jinishpotro.store vendor.jinishpotro.store

# অটোমেটেড ইউনিট ও গার্ড টেস্ট
docker compose exec app php tests/test_panel_separation_suite.php
```

ম্যানুয়াল `curl` উদাহরণ:
```bash
curl -Ik --resolve admin.jinishpotro.store:443:127.0.0.1 https://admin.jinishpotro.store/admin/login.php
curl -Ik --resolve admin.jinishpotro.store:443:127.0.0.1 https://admin.jinishpotro.store/checkout
curl -Ik --resolve jinishpotro.store:443:127.0.0.1 "https://jinishpotro.store/admin/orders.php?x=1"
```

---

## ৭. ব্রাউজার ভেরিফিকেশন চেকলিস্ট (ডিপ্লয়ের পর হাতে পরীক্ষা)

ডিপ্লয় সম্পন্ন হলে ব্রাউজারে নিচের প্রতিটি ধাপ মিলিয়ে নিন:

- **অ্যাডমিন প্যানেল (`https://admin.jinishpotro.store/admin/login.php`):**
  - [ ] অ্যাডমিন লগইন সফল হচ্ছে এবং ব্রাউজারে কেবল `jp_admin` কুকি সেট হচ্ছে (`HttpOnly`, `Secure`, `SameSite=Lax`, কোনো `Domain` নেই)।
  - [ ] একটি প্রোডাক্ট এডিট/সেভ এবং নতুন ইমেজ আপলোড সঠিকভাবে কাজ করছে এবং ছবি দেখা যাচ্ছে।
  - [ ] অর্ডার স্ট্যাটাস পরিবর্তন করা যাচ্ছে এবং গ্রাহকের ইমেইল কিউতে যাচ্ছে।
  - [ ] Admin → Email Templates থেকে টেস্ট/স্যাম্পল ইমেইল পাঠানো যাচ্ছে এবং ইমেইলে অ্যাডমিন লিংক `admin.jinishpotro.store`-এ যাচ্ছে।
  - [ ] `/checkout`, `/shop`, `/account`, `/metrics.php`, `/admin/install.php` অ্যাডমিন হোস্টে `404` দিচ্ছে।
- **স্টোরফ্রন্ট (`https://jinishpotro.store`):**
  - [ ] গ্রাহকের কার্টে প্রোডাক্ট যোগ, পেজ রিলোড, এবং কার্ট অক্ষত আছে।
  - [ ] গ্রাহকের লগইন এবং চেকআউট সম্পূর্ণভাবে আগের মতো কাজ করছে।
  - [ ] স্টোরফ্রন্টের সেশন কুকি নাম অপরিবর্তিত (`PHPSESSID`) ও `customer_remember` কুকি অক্ষত আছে।
  - [ ] স্টোরফ্রন্টে `/admin/orders.php?x=1` হিট করলে `https://admin.jinishpotro.store/admin/orders.php?x=1`-এ `302` রিডাইরেক্ট হয়।

---

## ৮. রোলব্যাক পদ্ধতি (শুধু `.env` পরিবর্তনের মাধ্যমে)

কোনো কোড রোলব্যাক বা ডাটাবেস পরিবর্তনের দরকার নেই। লিগ্যাসি এক-ডোমেইন আচরণে ফিরে যেতে `.env` ফাইলে নিচের মানগুলো খালি করে দিন:

```ini
ADMIN_HOST=
ADMIN_URL=
VENDOR_HOST=
VENDOR_URL=
ADMIN_ALLOWED_IPS=
SESSION_NAME_ADMIN=
SESSION_NAME_VENDOR=
```

তারপর কেবল অ্যাপ কন্টেইনার রিক্রিয়েট করুন:
```bash
docker compose up -d app
```
এতে `jinishpotro.store/admin/` পুনরায় আগের মতো কাজ করবে এবং কোনো প্যানেল গার্ড বা অতিরিক্ত ভহোস্ট থাকবে না।

---

## ৯. ট্রাবলশুটিং টেবিল

| সমস্যা | সম্ভাব্য কারণ | সমাধান |
|---|---|---|
| `admin.jinishpotro.store`-এ ব্রাউজারে HSTS/SSL এরর | সার্টিফিকেটে `admin.` সাবডোমেইন নেই, ফ্যালব্যাক সেলফ-সাইনড চলছে | কন্টেইনার লগে `[SSL] WARNING` দেখুন এবং `certbot --expand` চালিয়ে `docker compose restart app` করুন |
| `/admin/orders.php` রিডাইরেক্ট লুপ হচ্ছে | `ADMIN_REDIRECT_ENABLED` ভুলভাবে অ্যাডমিন ভহোস্টে চলে যাচ্ছে বা প্রক্সি `Host` ফরওয়ার্ড করছে না | `docker/apache.conf` ও প্রক্সির `Host` হেডার ফরওয়ার্ডিং পরীক্ষা করুন |
| অ্যাডমিন হোস্ট থেকে `404` আসছে (অথচ `/admin/` ইউআরএল ঠিক) | `ADMIN_ALLOWED_IPS` এ বর্তমান পাবলিক IP/CIDR নেই বা `TRUSTED_PROXIES` অনুপস্থিত | `.env`-এ `ADMIN_ALLOWED_IPS` ও `TRUSTED_PROXIES` পরীক্ষা করুন (স্বাস্থ্য পরীক্ষা করতে সাময়িকভাবে খালি করুন) |
| অর্ডার/রিভিউ ইমেইলে পুরোনো `jinishpotro.store/admin/...` লিংক যাচ্ছে | ডাটাবেসের `email_templates` রো-তে হার্ডকোডেড `/admin/` পাথ আছে | `php bin/audit-email-templates.php` চালিয়ে পাওয়া টেমপ্লেটগুলো অ্যাডমিন প্যানেলে প্লেসহোল্ডার (`{{admin_order_url}}`) দিয়ে আপডেট করুন |
| ক্রন জবে `ADMIN_HOST` বা `ADMIN_URL` পাচ্ছে না | `/etc/environment` পুরোনো ছিল | `docker compose restart app` করুন; `docker/entrypoint.sh` `ADMIN_` ও `VENDOR_` প্রিফিক্স ওভাররাইট করে দেয় |

---

## ১০. Level 2: আলাদা কন্টেইনার আর্কিটেকচার (`docker-compose.split.yml`)

Level 1 এক সপ্তাহ স্থিতিশীল চলার পর `docker-compose.split.yml` দিয়ে `proxy` (Nginx), `app-shop`, `app-admin`, ঐচ্ছিক `app-seller` (`--profile vendor`) এবং একক `scheduler` কন্টেইনার চালানো যাবে। মূল `docker-compose.yml` সম্পূর্ণ অপরিবর্তিত থাকে।

### ক. পাথ Allow-List অবস্থান ও প্রক্সি নীতি
- **পাথ Allow-List কন্টেইনার ভহোস্টেই রাখা হয়েছে** (`docker/entrypoint.sh` `APP_TLS=off` মোডেও `010-admin.conf` এবং `020-vendor.conf`-এ Task 5-এর strict allow-list সক্রিয় রাখে) এবং Nginx `proxy` হোস্ট অনুযায়ী রুট করে (`Host`, `X-Forwarded-For`, `X-Forwarded-Proto` ফরওয়ার্ড করে, `api/availability_stream.php`-এ বাফারিং বন্ধ রাখে, এবং `client_max_body_size 64m` অনুমোদন করে)।
- PHP-তে `is_https()`, Secure কুকি, HSTS, `FORCE_HTTPS` এবং `get_client_ip()` কেবল `TRUSTED_PROXIES` থেকে আসা `X-Forwarded-Proto` / `X-Forwarded-For` হেডার গ্রহণ করে।
- `APP_TLS=off` সেট থাকায় কন্টেইনার Apache কেবল পোর্ট `80`-এ চলে এবং SSL সেটআপ এড়িয়ে যায়।

### খ. প্রাক-শর্ত গেট (`bin/check-shared-state.php`)
- `shared-state-gate` সার্ভিস ও `entrypoint.sh` `SHARED_STATE=1` অবস্থায় `php bin/check-shared-state.php` পাস না করলে অ্যাপ সার্ভিস চালু হতে দেয় না।
- জরুরি প্রয়োজনে কেবল `SKIP_SHARED_STATE_CHECK=true` দিয়ে এটি ওভাররাইড করা যায় (প্রোডাকশনে সুপারিশকৃত নয়)।

### গ. প্রক্সি পোর্ট ৮০ দখলে রেখে SSL সার্টিফিকেট রিনিউয়াল
Nginx `proxy` পোর্ট `80` ধরে রাখায় `certbot --standalone` ছাড়াই webroot পদ্ধতিতে রিনিউ করা যাবে:

```bash
# হোস্টে certbot webroot রিনিউয়াল টেস্ট (পোর্ট ৮০ বন্ধ না করেই)
sudo certbot renew --webroot \
  -w /var/lib/docker/volumes/<project>_certbot_webroot/_data \
  --deploy-hook "docker compose -f docker-compose.split.yml exec -T proxy nginx -s reload" \
  --dry-run
```
*(বিকল্প হিসেবে প্রক্সি থামিয়ে `--standalone` ব্যবহার করতে পারেন: `docker compose -f docker-compose.split.yml stop proxy && sudo certbot renew && docker compose -f docker-compose.split.yml start proxy`)*

### ঘ. Level 2 যাচাইকরণ ও ফেইলিউর ড্রিল
```bash
docker compose -f docker-compose.split.yml up -d
./bin/verify-split.sh jinishpotro.store admin.jinishpotro.store
# ফেইলিউর ড্রিলসহ (app-admin ও Redis থামিয়ে পরীক্ষা):
./bin/verify-split.sh jinishpotro.store admin.jinishpotro.store --with-drills
```

### ঙ. এক-কমান্ডে Level 1 সিঙ্গেল-কন্টেইনারে রোলব্যাক (ডাটা লস ছাড়া)
যেহেতু `db_data`, `app_uploads`, এবং `redis_state_data` ভলিউম এবং ডাটাবেস শেয়ার্ড অবস্থায় থাকে, কোনো ডাটা লস ছাড়াই সিঙ্গেল-কন্টেইনারে ফেরা যায়:

```bash
# ১. স্প্লিট অ্যাপ ও প্রক্সি নামিয়ে দিন (ডাটা ভলিউম রেখে)
docker compose -f docker-compose.split.yml stop proxy app-shop app-admin scheduler && docker compose -f docker-compose.split.yml rm -f proxy app-shop app-admin scheduler

# ২. .env ফাইলে SHARED_STATE=0 করুন (এবং চাইলে Level 1 রাখুন বা ADMIN_HOST খালি করে লিগ্যাসি করুন)
# ৩. মূল সিঙ্গেল-কন্টেইনার স্ট্যাক চালু করুন
docker compose up -d
```
*(এক-লাইনে জরুরি রোলব্যাক: `docker compose -f docker-compose.split.yml down && SHARED_STATE=0 docker compose up -d` — ভলিউম `-v` ছাড়া কখনোই ডিলিট হয় না)।*
