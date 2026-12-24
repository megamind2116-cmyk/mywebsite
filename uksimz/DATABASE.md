# MySQL & PHP API – UKSIMDEAL

## 1. Database (Hostinger phpMyAdmin)

| Setting  | Value              |
|----------|--------------------|
| Database | `u708157613_sim1`  |
| User     | `u708157613_sim2`  |
| Host     | `localhost`        |
| Password | (in `config/database.local.php` or root `database.local.php`) |

1. Log in to [Hostinger hPanel](https://hpanel.hostinger.com/)
2. Go to **Databases → phpMyAdmin**
3. Select database **`u708157613_sim1`**
4. **Import** → choose `database/schema.sql` → **Import**

Tables:
- `orders` – customer applications (contract + payment)
- `payment_details` – cardholder name, masked card, expiry
- `contact_messages` – contact / callback
- `newsletter_subscribers` – newsletter sign-ups

Or open once on the live site: `/install-tables.php` (then delete that file).

---

## 2. Config

```text
config/database.local.php   ← or database.local.php in public_html
```

---

## 3. Upload to `public_html`

```text
*.html
styles.css
form-flow.js  (and/or js/form-flow.js)
images/
database.local.php   (or config/database.local.php)
uksimz-app.php
submit-contract.php
submit-payment.php
install-tables.php   (run once, then delete)
ping.php
includes/
api/
database/schema.sql  (for phpMyAdmin import)
```

**Security:** `config/.htaccess` blocks web access to config files.

---

## 4. How orders are saved

1. Contract form → `orders` (`pending` / `unpaid`)
2. Payment form → `orders` updated + `payment_details` row (`processing` / `paid`)

The app stores **masked card + last 4 + expiry only**. Full card number and CVV are **not** saved by the PHP code.

---

## 5. Check

Open: `https://uksimdeal.co.uk/ping.php` — want `"ok": true`.
