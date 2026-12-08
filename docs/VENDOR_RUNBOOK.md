# Vendor Portal Runbook (ভেন্ডর পোর্টাল পরিচালনা গাইড)

## ১. ডিপ্লয়মেন্ট ক্রম (অবশ্যই অনুসরণ করুন)
১. **ডাটাবেস ব্যাকআপ নিন:**
```bash
mysqldump -u <user> -p <db_name> > backup_before_vendor_$(date +%F_%H%M).sql
```
২. **একটি কপি ডাটাবেসে মাইগ্রেশন পরীক্ষা করুন:**
```bash
php bin/migrate.php status
php bin/migrate.php up
php bin/vendor-ledger-audit.php
```
৩. **V1–V3 ফ্ল্যাগ বন্ধ রেখে ডিপ্লয় করুন** (`VENDOR_PORTAL_ENABLED=false` এবং `marketplace_enabled=0`) এবং সাইট যাচাই করুন।
৪. **তারপর V4–V8 ডিপ্লয় করুন** এবং পোর্টাল চালু করুন।

## ২. পোর্টাল এবং মার্কেটপ্লেস চালু করা (Flags)
- `.env` ফাইলে যোগ করুন:
```env
VENDOR_PORTAL_ENABLED=true
VENDOR_HOST=vendor.jinishpotro.store
```
- অ্যাডমিন প্যানেল থেকে `settings` টেবিলে `marketplace_enabled = 1` সেট করুন (পাইলটের আগে `0` রাখুন)।

## ৩. প্রথম পাইলট ভেন্ডর তৈরি ও ইনভাইট ফ্লো
১. অ্যাডমিন প্যানেল &rarr; **Vendors** &rarr; **Add Vendor**।
২. ভেন্ডরের নাম, bKash নম্বর (`01XXXXXXXXX`), কমিশন ওভাররাইড (প্রয়োজনে), স্ট্যাটাস `active`, এবং Owner নাম ও ইমেইল দিন।
৩. সিস্টেম `vendor_welcome_set_password` ইমেইল পাঠাবে (৭২ ঘণ্টা মেয়াদী সিঙ্গেল-ইউজ লিংক)।
৪. ভেন্ডর `https://vendor.jinishpotro.store/set_password.php` থেকে পাসওয়ার্ড সেট করে লগইন করবে।

## ৪. পণ্য অনুমোদন রুটিন (Product Approvals)
- ভেন্ডর নতুন পণ্য `draft` হিসেবে সেভ করে **Submit for Review** চাপলে `pending_review` হয়।
- অ্যাডমিন **Product Approvals** থেকে পণ্য যাচাই করে **Approve** অথবা কারণ লিখে **Reject** করবেন।
- অনুমোদিত পণ্যে দাম ও স্টক পরিবর্তন তাৎক্ষণিক কার্যকর হয়; নাম/বিবরণ ইত্যাদি পরিবর্তন `vendor_product_changes`-এ রেকর্ড হয় যা এক ক্লিকে **Revert** করা যায়।

## ৫. দৈনিক অর্ডার ও হ্যান্ডওভার রুটিন
- গ্রাহক অর্ডার করলে `vendor_orders` তৈরি হয়। ভেন্ডর শুধু অর্ডার নম্বর ও নিজের আইটেম দেখবে (গ্রাহকের নাম, ফোন বা ঠিকানা কখনোই দেখবে না)।
- ভেন্ডর Seller Portal থেকে **Accept** &rarr; **Mark Packed** &rarr; **Mark Handed Over** করবে এবং প্যাকিং স্লিপ প্রিন্ট করবে।
- স্টোর পণ্য বুঝে পেলে অ্যাডমিন `order_view.php` থেকে **Confirm Received** চাপবেন।

## ৬. সাপ্তাহিক bKash পেমেন্ট রুটিন (Payouts)
১. অর্ডার `completed` (ডেলিভারড) হলে `vendor_hold_days` (ডিফল্ট ৭ দিন) পর ব্যালেন্স **Available** হয়।
২. অ্যাডমিন &rarr; **Vendor Payouts** থেকে `>= 500 BDT` ব্যালেন্সের ভেন্ডরদের জন্য **Generate Payout Batch** চাপুন।
৩. **Export Pending bKash CSV** ডাউনলোড করে bKash-এ পেমেন্ট পাঠান।
৪. প্রতিটি পেমেন্টের **bKash TrxID** বসিয়ে **Mark Paid** চাপুন (অথবা ব্যর্থ হলে **Fail** চাপুন যাতে টাকা আবার ব্যালেন্সে ফেরত আসে)।
৫. প্রতি সপ্তাহে অডিট চালান:
```bash
php bin/vendor-ledger-audit.php
```

## ৭. ভেন্ডর সাসপেনশন, রিফান্ড এবং ঋণাত্মক ব্যালেন্স
- ভেন্ডর **Suspend** করলে তার সব পণ্য সাথে সাথে স্টোরফ্রন্ট থেকে অদৃশ্য হয়ে যায় এবং ক্যাশ ইনভ্যালিডেট হয়।
- পেমেন্ট হয়ে যাওয়ার পর কোনো `completed` অর্ডার `cancelled` হলে `vendor_ledger`-এ `order_reversal` যোগ হয়ে ব্যালেন্স ঋণাত্মক (negative) হতে পারে, যা পরবর্তী অর্ডারের আয়ের সাথে সমন্বয় হবে।

## ৮. রোলব্যাক (জরুরি ফ্ল্যাগ বন্ধ করা)
কোনো সমস্যা হলে সাথে সাথে রোলব্যাক করুন:
- `VENDOR_PORTAL_ENABLED=false` (ভেন্ডর পোর্টাল বন্ধ হবে)
- `settings.marketplace_enabled = 0` (চেকআউট স্প্লিট বন্ধ হবে)

## ৯. নিরাপত্তা ও সীমাবদ্ধ ডাটাবেস ইউজার (Restricted DB User)
প্রোডাকশনে অ্যাপ্লিকেশন ডাটাবেস ইউজারের `vendor_ledger` টেবিলে `UPDATE` এবং `DELETE` পারমিশন তুলে নিন:
```sql
REVOKE UPDATE, DELETE ON <db_name>.vendor_ledger FROM '<app_db_user>'@'%';
FLUSH PRIVILEGES;
```

## ১০. পাইলট Go / No-Go চেকলিস্ট
- [ ] `php bin/vendor-lint.php` — 0 violations
- [ ] `php bin/check-visibility.php` — 0 violations
- [ ] `php bin/check-architecture.php` — 0 violations
- [ ] `php bin/vendor-ledger-audit.php` — 0 mismatches
- [ ] সব `tests/test_vendor_*.php` স্যুইট পাস করেছে
- [ ] ৫ জন পাইলট ভেন্ডরের bKash নম্বর ও ইনভাইট ইমেইল যাচাই সম্পন্ন
