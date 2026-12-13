# AGES Inscripciones — Pequeños Inventores

Plugin de WordPress / WooCommerce para el flujo completo de inscripción, reserva temporal de lugares, generación atómica de folios, pase imprimible en vivo y tablero operativo en tiempo real para **Pequeños Inventores — Taller de Robótica y Creatividad (Edición Demo)**.

> **Aviso de demostración pública (Secciones 6 y 16):** Demo pública del Hackatón México — utiliza datos ficticios y monto simbólico de **$0.01 MXN** real vía CoDi. Integración independiente construida sobre WooCommerce y el plugin `wc-codi-pey-gateway`; no representa afiliación oficial con Pey ni con Banco de México.

---

## Aislamiento de Propiedad Intelectual (IP)

Este repositorio (`ages-inscripciones`, Repo #2) es un repositorio Git completamente independiente de `bounty-wc-codi-gateway` (Repo #1). No duplica lógica de la API de Pey ni infraestructura AWS CDK: consume únicamente los hooks, filtros, metadatos HPOS-safe y eventos DOM públicos expuestos por `wc-codi-pey-gateway`.

---

## Arquitectura e Interfaces Consumidas (`wc-codi-pey-gateway`)

| Contrato | Uso en `ages-inscripciones` |
| --- | --- |
| Acción `codi_gw_payment_confirmed` (`$order, $payload`) | Asigna de forma atómica e idempotente el folio único (`PI-2026-A-001`, `PI-2026-B-001`, ...) y registra nota operativa. |
| Acción `codi_gw_payment_review_required` (`$order, $payload`) | Registra nota de envío a revisión manual en el Tablero sin emitir folio adicional hasta resolución. |
| Acciones `woocommerce_order_status_processing` / `completed` | Garantiza asignación de folio si un administrador resuelve manualmente un pedido `on-hold` desde WooCommerce Admin. |
| Filtro `codi_gw_order_status_response` (`$response, $order`) | Agrega `folio`, `groupName`, `childName`, `tutorName`, `schedule` y `kitName` al JSON de polling cuando el pago se confirma. |
| Evento DOM `codiGwPaymentConfirmed` | Escuchado por `ages-thankyou-pass.js` para revelar el **Pase de Inscripción** al instante sin recargar la página (`preventDefault()`). |
| Metadatos HPOS-safe (`$order->get_meta(...)`) | Lee `_codi_charge_id`, `_codi_mode`, `_codi_num_ref`, `_codi_expires_at`, `_codi_transaction_id`, `_codi_needs_review`, `_codi_review_reason`. |

---

## Estructura del Plugin

```text
ages-inscripciones/
├── README.md
├── scripts/
│   └── package_plugin.sh
├── tests/
│   └── test_ages_contract.py
└── wordpress-plugin/
    └── ages-inscripciones/
        ├── ages-inscripciones.php
        ├── includes/
        │   ├── class-ages-seeder.php
        │   ├── class-ages-reservation.php
        │   ├── class-ages-workshop.php
        │   └── class-ages-dashboard.php
        └── assets/
            ├── css/ages-inscripciones.css
            └── js/
                ├── ages-dashboard.js
                └── ages-thankyou-pass.js
```

---

## Funcionalidades Clave

1. **Seeder Idempotente (`class-ages-seeder.php`)**
   - Crea o sincroniza 2 productos simples de WooCommerce (`AGES-PI-GPO-A` Matutino 9:00–12:00 h y `AGES-PI-GPO-B` Vespertino 15:00–18:00 h), con stock de `10` lugares, `sold_individually = yes`, precio demo `$0.01 MXN` y precio de referencia `_ages_regular_ref_price = 650`.
   - Crea páginas `/pequenos-inventores/` (`[ages_taller]`) y `/tablero-ages/` (`[ages_tablero]`).
   - Configura el checkout de WooCommerce en modo clásico (`[woocommerce_checkout]`), guest checkout activo y moneda `MXN`.
   - Registra el rol de solo lectura `ages_reviewer` con capacidad `view_ages_dashboard` (también otorgada a `administrator` y `shop_manager`).
   - Incluye pantalla administrativa **WooCommerce → AGES Inscripciones** con botones para sincronizar/reparar o restablecer el cupo demo a 10 lugares.

2. **Reserva Temporal Sincronizada (`class-ages-reservation.php`)**
   - Configura `woocommerce_hold_stock_minutes = 15`.
   - Registra intervalo WP-Cron `ages_every_two_minutes` (120 s) y evento `ages_release_expired_reservations`.
   - Cancela pedidos `pending` cuya expiración CoDi haya superado `time() > (int) $expires_at + 90` (estrictamente después de la ventana de gracia de 60 s en AWS), agrega la nota `"Reserva temporal expirada — cupo liberado automáticamente."` y restaura stock con `wc_maybe_increase_stock_levels($order)`.

3. **Landing, Checkout Exprés y Folios (`class-ages-workshop.php`)**
   - `[ages_taller]`: tarjetas modernas con disponibilidad en vivo (`X de 10 lugares disponibles`), horario, kit incluido, precio de referencia tachado (`$650 MXN` → `$0.01 MXN`) y botón directo a checkout (`?ages_enroll_sku=...`).
   - Checkout simplificado: elimina campos de dirección innecesarios para agilizar la demo en ~15 segundos y agrega los campos de inscripción (`ages_tutor_name`, `ages_child_name`, `ages_child_age` de 6–12 años y `ages_notes`).
   - Generador atómico de folios (`PI-2026-A-001`, `PI-2026-B-001`, ...) usando bloqueo por pedido + incremento atómico en `$wpdb->options`.
   - Pase de Inscripción imprimible en `woocommerce_thankyou` que se revela automáticamente al dispararse `codiGwPaymentConfirmed`.

4. **Tablero Operativo en Vivo (`class-ages-dashboard.php` + `ages-dashboard.js`)**
   - Disponible en `/tablero-ages/` (`[ages_tablero]`), protegido por capacidad `view_ages_dashboard` y formulario de acceso para revisores/jueces.
   - Endpoint REST `GET /wp-json/ages/v1/dashboard` con `Cache-Control: no-store, no-cache, must-revalidate, max-age=0`, `Pragma: no-cache`, nonce `X-WP-Nonce` y consultas 100% HPOS-safe (`wc_get_orders()`).
   - Auto-actualización cada **4 segundos**, KPIs de Grupo A/B, **Kits por preparar** (1 por pedido confirmado), banner rojo de **Casos en revisión** con traducción exacta de los 5 códigos (`AMOUNT_MISMATCH`, `REFERENCE_MISMATCH`, `PAID_AFTER_EXPIRATION`, `DUPLICATE_PAYMENT_ON_QR`, `PAID_ON_CANCELLED_ORDER`) y renderizado DOM seguro con `textContent` (sin `innerHTML`).

---

## Empaquetado y Verificación

```bash
# Validar sintaxis JavaScript
node --check wordpress-plugin/ages-inscripciones/assets/js/ages-dashboard.js
node --check wordpress-plugin/ages-inscripciones/assets/js/ages-thankyou-pass.js

# Generar archivo instalable en WordPress
bash scripts/package_plugin.sh
# Salida: dist/ages-inscripciones.zip

# Ejecutar suite de verificación contractual
pytest tests/test_ages_contract.py -v -W error
```
