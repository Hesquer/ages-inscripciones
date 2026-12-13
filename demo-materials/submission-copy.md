# Paquete de Entrega — Hackatón México 2026 (`pey.build`)

- **Proyecto:** `AGES Inscripciones` (*Pequeños Inventores*)
- **Autor / Equipo:** Héctor Rafael Esquer Camacho (1 integrante)
- **Tracks:** Premio General (`ages-inscripciones`) + **WordPress Bounty** (`bounty-wc-codi-gateway`)
- **Demo pública (Landing e Inscripción):** `https://ages-inscripciones.18-218-110-82.sslip.io/`
- **Tablero operativo en vivo:** `https://ages-inscripciones.18-218-110-82.sslip.io/tablero-ages/`
- **Credenciales de jurado (solo lectura):** Usuario `jurado_ages` · Contraseña `AgesDemo2026!` (rol `ages_reviewer`, capacidad `view_ages_dashboard`)
- **Backend AWS CDK (`us-east-2`):** Stack `CodiGatewayStack` (`https://f0jz4mq33f.execute-api.us-east-2.amazonaws.com`)

> Copia y pega directamente las secciones **Descripción del Proyecto** e **Instrucciones para probar el Proyecto** en los campos correspondientes de `pey.build`.

---

## Descripción del Proyecto

**AGES Inscripciones (*Pequeños Inventores*)** es una plataforma de inscripciones y cobro en tiempo real con **CoDi®** sobre WordPress/WooCommerce y AWS Serverless, acompañada de **`bounty-wc-codi-gateway`**, una pasarela genérica de código abierto diseñada para el **WordPress Bounty**. *(Integración independiente; no afiliada ni respaldada oficialmente por Pey ni por Banco de México).*

**Impacto real en México:** En escuelas, talleres infantiles y PyMEs, aceptar pagos con tarjeta implica comisiones cercanas al 3.5 % + IVA, mientras validar transferencias SPEI con capturas de WhatsApp genera errores de cupo y horas de conciliación manual. AGES Inscripciones resuelve el caso real del taller *Pequeños Inventores* (dos grupos sabatinos con cupo de 10 lugares y entrega de kits) utilizando CoDi para acreditar pagos al instante con **0 % de comisión** y sincronizar plazas, folios y kits automáticamente.

**Uso integral de la API de Pey y CoDi:** El backend serverless en AWS orquesta todo el flujo mediante tres capacidades de Pey:
- **Código QR (`POST /codi/qr`):** Genera códigos QR CoDi dinámicos con monto exacto, referencia numérica y vigencia configurable para pagar desde cualquier app bancaria en México.
- **Notificación Push (`POST /codi/pn`):** Envía solicitudes de cobro directo a celulares de 10 dígitos, permitiendo completar el pago en el mismo dispositivo sin necesitar una segunda pantalla.
- **Standard Webhooks y fallback resiliente:** Recibe los eventos `codi.qr.payment_received` y `codi.pn.payment_received`, valida su firma criptográfica con `standardwebhooks`, deduplica eventos en DynamoDB por `webhook-id` y `transactionId` y dispara un callback HMAC-SHA256 hacia WordPress, respaldado por consulta en vivo vía `GET /charges/{chargeId}`.

**Ejecución técnica y separación modular:** La solución se entrega en dos repositorios independientes:
1. **`bounty-wc-codi-gateway` (WordPress Bounty):** Backend **AWS CDK (Python 3.12)** con API Gateway HTTP API, 3 Lambdas (`CreateChargeFn`, `PeyWebhookFn`, `GetChargeFn`), DynamoDB (3 GSIs y tabla de eventos con TTL) y **SSM Parameter Store** (`SecureString`), manteniendo todas las credenciales de Pey fuera de WordPress. El plugin WooCommerce es compatible con **Checkout Clásico, Checkout Blocks y HPOS**, incluye ventana de gracia de 60 segundos y clasifica 5 anomalías (`AMOUNT_MISMATCH`, `REFERENCE_MISMATCH`, `PAID_AFTER_EXPIRATION`, `DUPLICATE_PAYMENT_ON_QR`, `PAID_ON_CANCELLED_ORDER`).
2. **`ages-inscripciones` (Premio General):** Consume únicamente hooks, filtros y metadatos HPOS-safe de la pasarela (`codi_gw_payment_confirmed`, `codi_gw_payment_review_required`, `codi_gw_order_status_response`, evento DOM `codiGwPaymentConfirmed`) para emitir folios atómicos (`PI-2026-A-XXX` / `PI-2026-B-XXX`), liberar reservas expiradas con WP-Cron y revelar el pase imprimible sin recargar.

**UX y Originalidad:** Checkout exprés de ~15 segundos sin registro ni domicilio, pase imprimible inmediato y tablero en vivo (`/tablero-ages/`) con refresco cada 4 segundos para controlar cupos, kits por preparar y alertas CoDi.

---

## Instrucciones para probar el Proyecto

**Aviso importante de prueba pública:**
- Toda la demostración opera con **datos ficticios** (nombres de tutor, niño/a y correo de ejemplo). No captures información personal real.
- Cada pago CoDi procesa un monto simbólico de **$0.01 MXN real (no reembolsable)** a través de la cuenta oficial de pruebas de Pey, utilizando cualquier app bancaria en México habilitada con CoDi.

### Parte 1: Prueba en vivo — Premio General (`AGES Inscripciones`)

**URLs y credenciales de acceso:**
- **Landing e inscripciones:** `https://ages-inscripciones.18-218-110-82.sslip.io/`
- **Tablero operativo en vivo:** `https://ages-inscripciones.18-218-110-82.sslip.io/tablero-ages/`
- **Cuenta de jurado (solo lectura):** Usuario `jurado_ages` · Contraseña `AgesDemo2026!`

**Paso 1 — Abrir el Tablero de Operaciones en tiempo real:**
1. Abre `https://ages-inscripciones.18-218-110-82.sslip.io/tablero-ages/` en una pestaña dedicada.
2. Inicia sesión con `jurado_ages` / `AgesDemo2026!`.
3. Observa los indicadores iniciales: cupos de Grupo A (Matutino 9:00–12:00 h) y Grupo B (Vespertino 15:00–18:00 h), contador de **Kits por preparar**, sección de **Casos en revisión** y tabla de inscripciones con actualización automática cada **4 segundos**.

**Paso 2 — Inscripción en Grupo A con Código QR CoDi (`/codi/qr`):**
1. En otra pestaña abre `https://ages-inscripciones.18-218-110-82.sslip.io/`.
2. Haz clic en **Inscribirme en Grupo A**.
3. Llena el formulario simplificado con datos ficticios (ej. tutor *Sofía Hernández*, pequeño inventor *Mateo Hernández*, edad *9* años; correo opcional ficticio).
4. En **Pago con CoDi (QR o Notificación Push)** deja seleccionado **Código QR CoDi** y presiona **Realizar el pedido**.
5. En la pantalla del pedido aparecerán el código QR dinámico, la referencia numérica y el temporizador por **$0.01 MXN**. Escanea el QR desde tu app bancaria en la sección CoDi y autoriza el pago.
6. Sin recargar la página, al recibirse el webhook de Pey, el estado cambiará a confirmado y se desplegará automáticamente el **Pase de Inscripción** imprimible con folio único (`PI-2026-A-XXX`).
7. Regresa a la pestaña de `/tablero-ages/`: en menos de 4 segundos verás actualizado el cupo del Grupo A, incrementado **Kits por preparar** y registrado el pedido con folio, modalidad QR y `transactionId` de Pey.

**Paso 3 — Inscripción en Grupo B con Notificación Push CoDi (`/codi/pn`):**
1. Vuelve a `https://ages-inscripciones.18-218-110-82.sslip.io/` y selecciona **Inscribirme en Grupo B**.
2. Captura datos ficticios distintos, elige **Notificación Push CoDi (recibe el cobro en tu celular)**, ingresa un número celular mexicano de 10 dígitos afiliado a CoDi y presiona **Realizar el pedido**.
3. Abre la notificación push en tu celular y aprueba el cobro de **$0.01 MXN** en tu app bancaria (sin necesidad de segunda pantalla).
4. Verifica la confirmación automática en pantalla con folio `PI-2026-B-XXX` y su reflejo inmediato en el tablero. *(Si una orden queda pendiente sin pago, el sistema libera automáticamente la reserva al expirar).*

### Parte 2: Verificación técnica — WordPress Bounty (`bounty-wc-codi-gateway`)

El repositorio `bounty-wc-codi-gateway` es un entregable genérico completamente independiente del plugin de AGES. En producción corre sobre AWS CDK `CodiGatewayStack` en `us-east-2` (`https://f0jz4mq33f.execute-api.us-east-2.amazonaws.com`). Para auditarlo localmente o desplegarlo en tu propia infraestructura:

1. **Validar pruebas y JavaScript (en `bounty-wc-codi-gateway/`):**
   - Crea el entorno virtual: `python3 -m venv cdk/.venv && cdk/.venv/bin/pip install -r cdk/requirements.txt -r cdk/requirements-dev.txt`
   - Empaqueta las Lambdas sin Docker: `cdk/.venv/bin/python cdk/scripts/bundle_lambdas.py`
   - Ejecuta la suite completa (42 pruebas): `cdk/.venv/bin/pytest cdk/tests/ -v -W error`
   - Valida los assets JS sin compilación: `node --check` sobre `codi-blocks.js` y `codi-checkout-poll.js`.
2. **Despliegue propio en AWS CDK (opcional):**
   - Exporta `AWS_REGION` y ejecuta `cd cdk && npx aws-cdk bootstrap && npx aws-cdk deploy`.
   - Carga tus credenciales de Pey y tokens del gateway en AWS SSM Parameter Store (`SecureString`) con `bash cdk/scripts/setup_ssm_params.sh`.
   - Configura la URL `PeyWebhookUrl` (`<ApiBaseUrl>/webhooks/pey`) en Pey para los eventos `codi.qr.payment_received` y `codi.pn.payment_received`.
3. **Instalación del plugin genérico en WooCommerce:**
   - Genera el ZIP instalable con `bash scripts/package_plugin.sh` (crea `dist/wc-codi-pey-gateway.zip`).
   - Súbelo en cualquier WordPress 6.4+ / WooCommerce 8.0+ (moneda `MXN`, HTTPS público), actívalo y captura en **WooCommerce → Ajustes → Pagos → CoDi** únicamente `ApiBaseUrl`, el token compartido del gateway y el secreto HMAC de callback. Funciona en Checkout Clásico, Checkout Blocks y HPOS.
4. **Verificación del repositorio consumidor (en `ages-inscripciones/`):**
   - Ejecuta `bash scripts/package_plugin.sh` (`dist/ages-inscripciones.zip`) y `pytest tests/test_ages_contract.py -v -W error` (21 pruebas).

---

## Declaración de componentes previos y de terceros (Sección 9 y Sección 15)

### Autoría y Periodo de Construcción (Sección 9)
Todo el software central presentado en esta entrega —incluyendo la totalidad de **`bounty-wc-codi-gateway`** (infraestructura AWS CDK en Python 3.12, 3 funciones Lambda, modelo DynamoDB/SSM, scripts de empaquetado/despliegue, 42 pruebas automatizadas y el plugin genérico `wc-codi-pey-gateway`) y la totalidad de **`ages-inscripciones`** (plugin vertical de *Pequeños Inventores*, seeder idempotente, reservas temporales con WP-Cron, generador atómico de folios, pase imprimible, tablero operativo en vivo y 21 pruebas de contrato)— fue desarrollado desde cero durante el Periodo de Construcción oficial del Hackatón México (**14 de noviembre al 15 de diciembre de 2026**) por **Héctor Rafael Esquer Camacho**.

### Separación estricta de repositorios y propiedad intelectual (Sección 15)
- Ambos entregables residen en **repositorios Git independientes**:
  1. `bounty-wc-codi-gateway` — pasarela genérica reutilizable para WooCommerce (candidata al **WordPress Bounty**).
  2. `ages-inscripciones` — caso de uso vertical para *Pequeños Inventores* (candidato al **Premio General**).
- `ages-inscripciones` no duplica código de la API de Pey ni infraestructura de AWS CDK: interactúa únicamente con los contratos públicos expuestos por `wc-codi-pey-gateway` (acciones `codi_gw_payment_confirmed` y `codi_gw_payment_review_required`, filtro `codi_gw_order_status_response`, evento DOM `codiGwPaymentConfirmed` y metadatos HPOS-safe `_codi_*`).

### Licencias de código propio y dependencias de terceros

| Componente | Alcance | Licencia |
| :--- | :--- | :--- |
| Código propio — Backend AWS CDK, Lambdas, scripts y pruebas (`bounty-wc-codi-gateway`) | Código de autoría propia | **MIT License** |
| Código propio — Plugins de WordPress (`wc-codi-pey-gateway` y `ages-inscripciones`) | Código de autoría propia | **GPL-2.0-or-later** |
| **WordPress** (6.4+) | CMS base / plataforma | **GPLv2+** |
| **WooCommerce** (8.0+) | Plataforma de e-commerce y pedidos HPOS | **GPLv3** |
| **AWS CDK (`aws-cdk-lib`, `constructs`)** | Infraestructura como código | **Apache-2.0** |
| **`boto3`** | SDK de AWS para Python en Lambdas y scripts | **Apache-2.0** |
| **`standardwebhooks`** | Verificación criptográfica de Standard Webhooks | **MIT** |
| **`pytest`** | Framework de pruebas automatizadas | **MIT** |
| **Python 3.12 stdlib** | Runtime estándar de Lambdas y herramientas | **PSF License** |
| **Let's Encrypt / Certbot** | Provisión de certificados TLS/HTTPS públicos | **Apache-2.0** |
| **`sslip.io` DNS** | Resolución DNS wildcard pública para URL de demo HTTPS | Servicio DNS público (sin código propietario incrustado) |

### Cumplimiento de privacidad y uso de marca (Secciones 6 y 16)
- **Cero datos reales de familias o menores:** La demo pública utiliza exclusivamente nombres, edades y correos ficticios; el número celular en modalidad Notificación Push se almacena enmascarado en los metadatos del pedido; y el acceso de lectura al Tablero AGES requiere autenticación (`jurado_ages`).
- **Independencia de marca:** El nombre `AGES Inscripciones` y ambos plugins aclaran explícitamente que son integraciones independientes sin afiliación oficial con Pey ni con Banco de México.

---

## Guion de Video Demo (máximo 2:45 min — límite oficial 3:00 min)

> **Formato recomendado:** Grabación de pantalla en 1080p + recuadro de cámara o captura móvil en vivo para autorizar los dos pagos de `$0.01 MXN`. Duración objetivo: **2:45 min** (deja 15 s de margen antes del límite oficial de 3:00 min).

| Tiempo | Pantalla / Toma visual | Narración (Voz en off) |
| :--- | :--- | :--- |
| **`0:00 – 0:20`** | Abrir `https://ages-inscripciones.18-218-110-82.sslip.io/`. Hacer scroll suave mostrando Grupo A, Grupo B, disponibilidad en vivo (`X de 10 lugares`), `$650 MXN` tachado → `$0.01 MXN` y aviso de datos ficticios. | *"En México, escuelas y talleres infantiles como Pequeños Inventores pierden hasta ~3.5 % más IVA en comisiones de tarjeta o concilian transferencias SPEI manualmente por WhatsApp. Con **AGES Inscripciones** y **CoDi vía Pey**, automatizamos la inscripción, el cobro inmediato con **0 % de comisión** y la gestión de cupos y kits sobre WooCommerce y AWS."* |
| **`0:20 – 1:05`** | Clic en **Inscribirme en Grupo A**. Llenar datos ficticios en ~10 s, dejar **Código QR CoDi** y pulsar **Realizar el pedido**. Mostrar el QR dinámico de `$0.01 MXN`. En recuadro móvil, abrir app bancaria, escanear QR y confirmar. Sin recargar la pantalla, se muestra el **Pase de Inscripción** (`PI-2026-A-XXX`). Cambiar a la pestaña de `/tablero-ages/` (`jurado_ages`): mostrar actualización automática en ≤4 s (cupo, **Kits por preparar** y `transactionId` de Pey). | *"Vamos en vivo con el Grupo A. El tutor captura datos ficticios en un checkout de 15 segundos sin registro previo y elige QR CoDi. Nuestro backend en AWS llama a `POST /codi/qr` de Pey y genera el cobro por un centavo real. Al pagar desde la app bancaria, Pey dispara el Standard Webhook `codi.qr.payment_received`; nuestra Lambda valida la firma, actualiza WooCommerce y la pantalla revela al instante el pase imprimible con folio atómico. En el Tablero AGES, la disponibilidad y los kits por preparar se actualizan solos cada 4 segundos."* |
| **`1:05 – 1:45`** | Regresar a `/` y hacer clic en **Inscribirme en Grupo B**. Llenar datos ficticios, elegir **Notificación Push CoDi**, escribir celular de 10 dígitos y enviar pedido. Mostrar la notificación push llegando al mismo celular (sin segunda pantalla), aprobar `$0.01 MXN` y mostrar el pase `PI-2026-B-XXX` + actualización inmediata en `/tablero-ages/`. | *"¿Y si el padre de familia está navegando desde su propio celular y no puede escanear un QR en otra pantalla? Elegimos Grupo B y **Notificación Push CoDi** vía `POST /codi/pn`. La solicitud llega directo a su app bancaria, autoriza el centavo en un toque y el webhook `codi.pn.payment_received` confirma su lugar, emite el folio del Grupo B y suma su kit en el tablero."* |
| **`1:45 – 2:20`** | Mostrar brevemente el diagrama de arquitectura en `bounty-wc-codi-gateway/README.md`, la consola/código CDK (`CreateChargeFn`, `PeyWebhookFn`, `GetChargeFn`, DynamoDB, SSM), el banner de **Casos en revisión** en `/tablero-ages/` (mencionando los 5 códigos de anomalía) y los ajustes de WooCommerce + ZIP `dist/wc-codi-pey-gateway.zip`. | *"Técnicamente separamos la solución en dos repositorios limpios. Primero, nuestro entregable para el **WordPress Bounty**: una pasarela WooCommerce genérica compatible con Checkout Clásico, Blocks y HPOS, respaldada por AWS CDK en Python, DynamoDB con deduplicación e idempotencia, detección de 5 anomalías de pago y secretos de Pey aislados en AWS SSM Parameter Store. Segundo, **AGES Inscripciones**, que consume exclusivamente los hooks públicos de la pasarela."* |
| **`2:20 – 2:45`** | Vista lado a lado del Pase Imprimible (`PI-2026-A-XXX`) y el Tablero AGES actualizado en vivo. | *"Cero comisiones bancarias, conciliación SPEI automática en segundos, protección contra sobreventa de lugares y un plugin genérico listo para cualquier tienda WooCommerce en México. Muchas gracias."* |

---

## Checklist final de entrega en `pey.build`

> **Ventana recomendada de envío:** Antes del **martes 15 de diciembre de 2026, 18:00 h (Hermosillo)** *(cierre oficial del hackatón: martes 15 de diciembre de 2026, 23:59 h CDMX / 22:59 h Hermosillo)*.

- [ ] **Prueba en incógnito (Landing y Checkout):** Abrir `https://ages-inscripciones.18-218-110-82.sslip.io/` en ventana privada, verificar certificado HTTPS válido (sin advertencias TLS) y confirmar que Grupo A y Grupo B muestran disponibilidad y checkout exprés.
- [ ] **Prueba en incógnito (Tablero AGES):** Abrir `https://ages-inscripciones.18-218-110-82.sslip.io/tablero-ages/` en ventana privada, iniciar sesión con `jurado_ages` / `AgesDemo2026!` y comprobar que el refresco cada 4 segundos funciona y la cuenta no tiene acceso de administración.
- [ ] **Video Demo verificado:** Confirmar duración `<= 3:00` min (ideal `<= 2:45` min), audio inteligible y visibilidad configurada como **Pública** o **No listada (Unlisted)** en la URL pegada en `pey.build`.
- [ ] **Casilla WordPress Bounty y repositorios:** Confirmar en `pey.build` que está marcada la participación en el **WordPress Bounty** y que ambos repositorios públicos (`ages-inscripciones` y `bounty-wc-codi-gateway`) muestran su código, README y licencias al día.
- [ ] **Rotación de llave IAM de AWS:** Rotar o desactivar la llave de acceso IAM utilizada durante el aprovisionamiento inicial en AWS y confirmar que no quede ninguna credencial temporal activa innecesaria.
- [ ] **Auditoría cero secretos en Git:** Verificar en ambos repositorios (`git log -p` / búsqueda de texto) que no exista ninguna llave de acceso IAM, llave de API de Pey, secreto de webhook ni token compartido expuesto en commits o archivos rastreados.
- [ ] **Cumplimiento de reglas (Secciones 6 y 16):** Confirmar que el título es `AGES Inscripciones` (sin insinuar afiliación oficial con Pey o Banco de México) y que no hay datos personales reales de familias o menores en los pedidos visibles de la demo.
- [ ] **Congelar despliegues (Freeze):** Mantener el servidor EC2 y el stack `CodiGatewayStack` (`us-east-2`) congelados sin cambios riesgosos hasta el **19 de diciembre de 2026**, y conservar la demo viva y operativa preferentemente hasta el **31 de enero de 2027**.
