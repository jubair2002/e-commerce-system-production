# Jinishpotro মনিটরিং স্ট্যাক (Prometheus + Grafana + Alertmanager)

এই ডিরেক্টরিতে `jinishpotro.store`-এর জন্য সম্পূর্ণ প্রোডাকশন মনিটরিং স্ট্যাক রয়েছে (`jp-monitoring` Docker Compose প্রজেক্ট)।

---

## ১. আর্কিটেকচার ও মেমোরি বাজেট (মোট ~১.৩৮ GB / ১.৫ GB বাজেট)

| সার্ভিস | ইমেজ ভার্সন | মেমোরি লিমিট | কাজ |
|---|---|---|---|
| `prometheus` | `prom/prometheus:v2.55.1` | `512m` | ১৫ দিন / ৫ GB রিটেনশন, রুল মূল্যায়ন ও স্ক্রেপিং |
| `alertmanager` | `prom/alertmanager:v0.27.0` | `96m` | বাংলা HTML ইমেইল অ্যালার্ট (STARTTLS 587 / SSL 465) |
| `grafana` | `grafana/grafana-oss:11.3.1` | `256m` | ৬টি ড্যাশবোর্ড (`127.0.0.1:3000` মাত্র) |
| `node-exporter` | `prom/node-exporter:v1.8.2` | `48m` | হোস্ট CPU/RAM/Disk/Net + Textfile কালেক্টর |
| `cadvisor` | `gcr.io/cadvisor/cadvisor:v0.49.1` | `192m` | সব Docker কন্টেইনারের CPU, RAM ও রিস্টার্ট |
| `mysqld-exporter` | `prom/mysqld-exporter:v0.15.1` | `64m` | MySQL 8.0 (`jinispotro_db`) অভ্যন্তরীণ মেট্রিক্স |
| `redis-exporter-cache` | `oliver006/redis_exporter:v1.66.0` | `32m` | `redis-cache:6379` মেট্রিক্স |
| `redis-exporter-state` | `oliver006/redis_exporter:v1.66.0` | `32m` | `redis-state:6379` মেট্রিক্স |
| `blackbox-exporter` | `prom/blackbox-exporter:v0.25.0` | `48m` | HTTP প্রোব ও SSL/TLS সার্টিফিকেট মেয়াদ যাচাই |
| `sql-exporter` | `burningalchemist/sql_exporter:0.15.0` | `96m` | কাস্টম বিজনেস মেট্রিক্স (`jp_*`) ৬০ সেকেন্ডে |

- **অ্যাপ নেটওয়ার্ক:** `e-commerce-system-production_jinispotro_net` (External)
- **অভ্যন্তরীণ নেটওয়ার্ক:** `monitoring_net`

---

## ২. নিরাপত্তা মডেল

- **কোনো পাবলিক পোর্ট নেই:** Prometheus (`9090`), Alertmanager (`9093`), এক্সপোর্টারগুলো এবং Grafana কোনোটিই `0.0.0.0`-এ খোলা নয়। কেবল Grafana `127.0.0.1:3000`-এ বাইন্ড করা।
- **SSH টানেল দিয়ে Grafana ব্যবহার:**
  ```bash
  ssh -L 3000:127.0.0.1:3000 ubuntu@65.2.174.187
  ```
  এরপর ব্রাউজারে খুলুন: `http://localhost:3000` (`admin` + `monitoring/secrets/grafana_admin_password` ফাইলের পাসওয়ার্ড)।
- **ঐচ্ছিক HTTPS রিভার্স প্রক্সি:** ডোমেইনের পেছনে হোস্ট করতে চাইলে `monitoring/.env`-এ `GF_SERVER_ROOT_URL=https://monitor.jinishpotro.store` ও `GF_COOKIE_SECURE=true` সেট করুন এবং Nginx/Caddy দিয়ে `127.0.0.1:3000`-এ প্রক্সি করুন (পাবলিক অ্যাক্সেস IP বা Basic Auth দিয়ে সীমাবদ্ধ রাখুন)।
- **`metrics.php` প্রোটেকশন ও Docker NAT নোট:**
  - `docker/apache.conf`-এ `SetEnvIf Authorization` দিয়ে Bearer টোকেন PHP-তে পাঠানো হয় এবং `<Files "metrics.php">` দিয়ে কেবল `127.0.0.1`, `10.0.0.0/8`, `172.16.0.0/12`, `192.168.0.0/16` অনুমোদিত।
  - `mod_remoteip` কেবল প্রাইভেট প্রক্সি রেঞ্জ থেকে আসা `X-Forwarded-For` বিশ্বাস করে। তবে Docker-এর `userland-proxy` বা নির্দিষ্ট NAT কনফিগারেশনে বাইরের ক্লায়েন্ট কখনো কখনো Docker ব্রিজ গেটওয়ে (`172.x.x.1`) সোর্স IP হিসেবে আসতে পারে — তাই ডিপ্লয়ের পর বাইরের একটি মেশিন থেকে নিচের কমান্ড চালিয়ে `403 Forbidden` নিশ্চিত করুন:
    ```bash
    curl -i https://jinishpotro.store/metrics.php
    ```
  - **Prometheus অভ্যন্তরীণ TLS নোট:** `https://app/metrics.php` স্ক্রেপ করার সময় কন্টেইনারের ভেতরে হোস্টনেম `app` হওয়ায় `jinishpotro.store` সার্টিফিকেটের SAN মেলে না; তাই কেবল এই অভ্যন্তরীণ হপে `insecure_skip_verify: true` রাখা হয়েছে। বাইরের SSL মেয়াদ Blackbox প্রোবে `insecure_skip_verify: false` দিয়ে আসল ডোমেইনে যাচাই হয়।

---

## ৩. প্রথমবার সেটআপ (ক্রম অনুসরণ করুন)

১. **হোস্ট ডেটা ডিরেক্টরি ও পারমিশন তৈরি:**
   ```bash
   sudo mkdir -p /opt/jinispotro/monitoring-data/{prometheus,alertmanager,grafana,textfile_collector}
   sudo chown -R 65534:65534 /opt/jinispotro/monitoring-data/prometheus /opt/jinispotro/monitoring-data/alertmanager
   sudo chown -R 472:472 /opt/jinispotro/monitoring-data/grafana
   sudo chmod 755 /opt/jinispotro/monitoring-data/textfile_collector
   ```

২. **সিক্রেটস ও SMTP কনফিগারেশন তৈরি:**
   ```bash
   cd ~/e-commerce-system-production/monitoring
   ./bin/init-secrets.sh
   ```

৩. **MySQL মনিটরিং ইউজার তৈরি (`jp_exporter`, `jp_metrics`):**
   ```bash
   ./bin/create-db-users.sh
   ```

৪. **স্ট্যাক চালু করা:**
   ```bash
   docker compose --env-file .env up -d
   ```

৫. **যাচাই, SMTP এবং টেস্ট অ্যালার্ট পরীক্ষা:**
   ```bash
   ./bin/verify.sh
   ./bin/test-smtp.sh
   ./bin/test-alert.sh
   ```

৬. **অফলাইন ভ্যালিডেশন কমান্ড (প্রয়োজনে চালাতে পারেন):**
   ```bash
   docker compose -f monitoring/docker-compose.yml config -q
   docker run --rm -v "$(pwd)/monitoring/prometheus:/etc/prometheus:ro" --entrypoint promtool prom/prometheus:v2.55.1 check config /etc/prometheus/prometheus.yml
   docker run --rm -v "$(pwd)/monitoring/prometheus:/etc/prometheus:ro" --entrypoint promtool prom/prometheus:v2.55.1 check rules /etc/prometheus/rules/alerts.yml
   docker run --rm -v "$(pwd)/monitoring/alertmanager:/etc/alertmanager:ro" --entrypoint amtool prom/alertmanager:v0.27.0 check-config /etc/alertmanager/alertmanager.generated.yml
   ```

---

## ৪. হোস্ট ব্যাকআপ ও ক্লিনআপ ইন্টিগ্রেশন

`/opt` সরাসরি এডিট না করে নিচের স্নিপেট দুটির লাইনগুলো হোস্টের `/opt/jinispotro/backup_db.sh` এবং `/opt/jinispotro/cleanup.sh`-এর শেষে যোগ করুন:
- `monitoring/host/backup_db.sh.snippet` (`jp_backup_last_success_timestamp_seconds`, `jp_backup_last_size_bytes`, `jp_backup_last_duration_seconds`)
- `monitoring/host/cleanup.sh.snippet` (`jp_cleanup_last_success_timestamp_seconds`, `jp_cleanup_freed_bytes`)

উভয় স্নিপেট আগে টেম্প ফাইলে লিখে `mv -f` দিয়ে অ্যাটমিকভাবে `/opt/jinispotro/monitoring-data/textfile_collector/*.prom` আপডেট করে।

---

## ৫. দৈনন্দিন অপারেশন

- **চালু করা:** `cd ~/e-commerce-system-production/monitoring && docker compose --env-file .env up -d`
- **বন্ধ করা (ডেটা অক্ষত রেখে):** `docker compose down`
- **ভার্সন আপগ্রেড:** `docker-compose.yml`-এ ইমেজ ট্যাগ পরিবর্তন করে `docker compose pull && docker compose up -d`
- **মনিটরিং ডেটা ব্যাকআপ:**
  ```bash
  sudo tar -czf /opt/jinispotro/monitoring-backup-$(date +%F).tar.gz -C /opt/jinispotro monitoring-data
  ```
- **রিস্টোর:** স্ট্যাক `down` করে `sudo tar -xzf monitoring-backup-YYYY-MM-DD.tar.gz -C /opt/jinispotro` এবং `up -d`।

---

## ৬. নতুন সার্ভার টার্গেট ও কাস্টম মেট্রিক যোগ করা

- **নতুন সার্ভার টার্গেট:** `monitoring/docker-compose.yml` এডিট না করেই `monitoring/prometheus/targets/node.yml` (বা যেকোনো `targets/*.yml`) ফাইলে নতুন `- targets: ['10.0.1.25:9100']` যোগ করুন; Prometheus স্বয়ংক্রিয়ভাবে রিলোড করবে।
- **নতুন `sql_exporter` কাস্টম মেট্রিক উদাহরণ** (`monitoring/sql_exporter/collectors/jinishpotro_business.collector.yml`-এ যোগ করুন, অবশ্যই `jp_` প্রিফিক্স দিয়ে):
  ```yaml
  - metric_name: jp_orders_shipped_today
    type: gauge
    help: "Orders marked shipped today (Asia/Dhaka)"
    values: [val]
    query: |
      SELECT COUNT(*) AS val
      FROM orders
      WHERE status = 'shipped'
        AND updated_at >= TIMESTAMP(DATE(CONVERT_TZ(UTC_TIMESTAMP(), '+00:00', '+06:00')));
  ```
  তারপর `docker compose restart sql-exporter`।

---

## ৭. ফেইলিউর ড্রিল ও ট্রাবলশুটিং

### ফেইলিউর ড্রিল (পরীক্ষা)
| পরীক্ষা | কমান্ড | প্রত্যাশিত অ্যালার্ট |
|---|---|---|
| Redis Cache বন্ধ করা | `docker stop jp_redis_cache` (বা `redis-cache`) | `RedisDown` (`role="cache"`), `AppRedisDown` |
| App বন্ধ করা | `docker compose stop app` | `SiteDown` (২ মিনিট পর; এবং `High5xxRate`/`ScrapeTargetDown` ইনহিবিট হবে) |
| Metrics Token নষ্ট করা | `secrets/metrics_token`-এ ভুল টোকেন বসিয়ে রিলোড | `ScrapeTargetDown` (`job="jinispotro_app"`) |

### ট্রাবলশুটিং টেবিল
| সমস্যা | কারণ | সমাধান |
|---|---|---|
| Grafana পেজে ডেটা নেই | Prometheus টার্গেট ডাউন বা `app_net` সংযুক্ত নয় | `./bin/verify.sh` চালান এবং মূল অ্যাপ চালু আছে কিনা দেখুন |
| `metrics.php` 401 এরর দেয় | `secrets/metrics_token` এবং মূল `.env`-এর `METRICS_TOKEN` আলাদা | `init-secrets.sh` আবার চালান বা উভয় জায়গায় একই টোকেন দিন |
| `sql_exporter` এরর দেয় | `jp_metrics` ইউজারের পাসওয়ার্ড বা GRANT মিসিং | `./bin/create-db-users.sh` চালান ও `docker logs jp_sql_exporter` দেখুন |
| ইমেইল অ্যালার্ট আসে না | SMTP হোস্ট/পোর্ট/অ্যাপ-পাসওয়ার্ড ভুল বা পোর্ট ২৫ ব্লকড | `./bin/test-smtp.sh` চালিয়ে পোর্ট ৫৮৭ STARTTLS যাচাই করুন |

---

## ৮. যা কখনো চালাবেন না

1. **`docker compose down -v`** — এটি ভলিউম বা ডেটা মুছে ফেলতে পারে।
2. **পাবলিক ইন্টারনেটে `9090`, `9093`, `9100`, `9104`, `9399`, `3000` পোর্ট খোলা** — AWS Security Group-এ এগুলো কখনো `0.0.0.0/0` করবেন না।
3. **`secrets/` বা `.env` গিটে কমিট করা** — `.gitignore`-এ এগুলো ব্লক করা আছে।

---

## ৯. Not implemented (স্কিমা ও বর্তমান কোড নোট)

- সব নির্ধারিত বিজনেস মেট্রিক আসল `sql/schema.sql` অনুযায়ী তৈরি করা হয়েছে।
- যেহেতু মূল অ্যাপ থেকে `cron/collect_metrics.php` সরানো হয়েছে, `system_metrics` টেবিলে নতুন সারি না পড়লে `jp_system_metrics_last_row_age_seconds` `-1` দেখাবে (কোনো এরর ছাড়াই)। প্রয়োজন না হলে `alerts.yml` থেকে `CollectMetricsCronStale` বন্ধ রাখতে পারেন।
