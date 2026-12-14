# AGENTS.md — AGES Inscripciones (Pequeños Inventores)

Read `HANDOFF_CODEX.md` first before making any edits.

## Hard Rules (Hackatón México 2026 — Deadline: Tue Dec 15, 2026 22:59 Hermosillo / 23:59 CDMX)

1. **Strict IP Isolation (Section 15):**
   - **DO NOT touch** the sibling repository `bounty-wc-codi-gateway`. It is frozen, reviewed, and 100% generic for the WordPress Bounty ($60,000 MXN).
   - All visual/UX enhancements for *Pequeños Inventores* live exclusively inside this repo (`ages-inscripciones`).
2. **Never break the payment/webhook/folio contract with `wc-codi-pey-gateway`:**
   - Preserve hooks/filters: `codi_gw_payment_confirmed`, `codi_gw_payment_review_required`, `codi_gw_order_status_response`, DOM event `codiGwPaymentConfirmed`.
   - Preserve HPOS compatibility (`$order->get_meta()`, `$order->update_meta_data()`, `$order->save()`, `wc_get_orders()` — NEVER use `get_post_meta`/`update_post_meta` on orders).
   - Preserve timing sync: `woocommerce_hold_stock_minutes = 15`, WP-Cron release at `_codi_expires_at + 90` s.
   - Preserve XSS-safe JS (`textContent` / DOM nodes only — NEVER `innerHTML` with dynamic data).
3. **No mocks & no real personal data (Sections 8 & 16):**
   - Never add fake/simulator payment buttons. Demo uses real `$0.01 MXN` CoDi payments via Pey production API and fictional family/child names only.
   - Never claim official affiliation with Pey or Banco de México.
4. **No secrets in Git:**
   - Never commit `.pem` SSH keys, AWS credentials, `PEY_API_KEY`, `whsec_...`, or WP admin passwords.

## Verification & Deploy Commands

```bash
# 1. JS syntax check (include any new JS files)
node --check wordpress-plugin/ages-inscripciones/assets/js/*.js

# 2. Build installable WordPress plugin ZIP
bash scripts/package_plugin.sh

# 3. Contract & security test suite (must pass 100% with 0 warnings)
pytest tests/test_ages_contract.py -v -W error

# 4. Deploy updated plugin ZIP to AWS Lightsail (requires ~/.ssh/ages-wp-key.pem)
scp -i ~/.ssh/ages-wp-key.pem dist/ages-inscripciones.zip admin@18.218.110.82:/tmp/
ssh -i ~/.ssh/ages-wp-key.pem admin@18.218.110.82 '
  cd /var/www/html &&
  wp plugin install /tmp/ages-inscripciones.zip --force --activate &&
  rm -f /tmp/ages-inscripciones.zip &&
  find wp-content/plugins/ages-inscripciones -name "*.php" -exec php -l {} \;
'
```
