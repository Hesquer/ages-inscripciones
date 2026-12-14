# Handoff & Plan Final para Codex — AGES Inscripciones (Pequeños Inventores)

**Última actualización:** Lunes 14 de diciembre de 2026  
**Cierre de entregas (`pey.build`):** Martes 15 de diciembre de 2026, **22:59 Hermosillo (23:59 CDMX)**  
**Anuncio de ganadores:** Sábado 19 de diciembre de 2026  
**Autor / Integrante único:** Héctor Rafael Esquer Camacho (`Hesquer`)

---

## 1. Estado Actual del Proyecto y Mapa de Valor

El sistema **ya está 100% funcional en producción** sobre AWS con pagos reales CoDi (`$0.01 MXN` vía QR `/codi/qr` y Notificación Push `/codi/pn`, webhooks firmados con Standard Webhooks, folios atómicos y Tablero Operativo actualizándose en vivo cada 4 s).

### Entorno en Vivo (AWS `us-east-2`)
| Componente | URL / Identificador | Estado |
| :--- | :--- | :--- |
| **Landing Pública (Pequeños Inventores)** | `https://ages-inscripciones.18-218-110-82.sslip.io/` | ✅ HTTP 200 · TLS Let's Encrypt (hasta 2027-03-13) |
| **Tablero Operativo AGES (en vivo)** | `https://ages-inscripciones.18-218-110-82.sslip.io/tablero-ages/` | ✅ HTTP 200 · Solo-lectura jurado: `jurado_ages` / `AgesDemo2026!` |
| **Backend AWS CDK (`CodiGatewayStack`)** | `https://f0jz4mq33f.execute-api.us-east-2.amazonaws.com` | ✅ En vivo (`us-east-2`) · **CONGELADO** |
| **Servidor WordPress (AWS Lightsail)** | IP Estática `18.218.110.82` (`micro_3_0`, Debian 12, PHP 8.5, WP 7.2, WC 11.3.2) | ✅ En vivo · SSH user `admin` |

### Dos Repositorios Independientes (Protección de IP — Sección 15)
1. **`Hesquer/bounty-wc-codi-gateway`** (**CONGELADO — NO MODIFICAR**)
   - Entregable genérico del **WordPress Bounty ($60,000 MXN + 12 meses Plan MAX)**.
   - Stack obligatorio cumplido al 100%: AWS CDK (Python) + 3 Lambdas Python 3.12 + API Gateway HTTP API + 2 tablas DynamoDB (3 GSIs + TTL) + SSM SecureString + plugin genérico WooCommerce (`wc-codi-pey-gateway v1.0.1`, compatible con Classic Checkout, Checkout Block y HPOS).
   - Pruebas: **42/42 `pytest` pasando**, 0 menciones a AGES, 0 secretos en Git.
2. **`Hesquer/ages-inscripciones`** (**AQUÍ TRABAJA CODEX**)
   - Producto propio para **Premio General** (1° $60k / 2° $30k / 3° $15k MXN + Google Day CDMX + Plan MAX; conservas 100% tu IP).
   - Plugin WordPress independiente (`ages-inscripciones v1.1.1`) + textos listos para `pey.build` en `demo-materials/submission-copy.md`.
   - Pruebas: **21/21 `pytest` pasando**, `php -l` limpio en servidor.

### Cuánto Vale Cada Parte en la Rúbrica Oficial (y Dónde Maximizar Puntos Hoy)
| Criterio oficial | Peso | Estado actual | Retorno del sprint final con Codex |
| :--- | :---: | :---: | :--- |
| **Uso de CoDi y API de Pey** *(1er desempate)* | **30%** | ~95% | Ya resuelto en producción (QR + Push + webhooks + idempotencia). Solo lucirlo en el video. |
| **Impacto y relevancia** *(2do desempate)* | **25%** | ~85% | Caso real mexicano (Idea #18 oficial). Reforzar ahorro de 0% comisión y conciliación automática. |
| **Ejecución técnica** | **15%** | ~95% | Stack AWS CDK + 63 tests + equipo de 1 persona. **No tocar Repo #1.** |
| **Experiencia y diseño** | **15%** | ~75% → **~98%** | **Mayor retorno visual:** Escena interactiva Ciudad de Robots + tarjetas limpias con alto contraste. |
| **Originalidad** | **15%** | ~65% → **~95%** | **Mayor diferenciador:** Convierte un registro de taller en una experiencia viva e inolvidable. |

### Costo Real de Infraestructura
- Lambda + API Gateway + DynamoDB + SSM Standard: **~$0 USD/mes** (micro-uso de demo / Free Tier).
- AWS Lightsail `micro_3_0` (1 GB RAM): **$7 USD/mes** (primeros 90 días cubiertos en Free Tier de cuentas nuevas).
- Dominio `sslip.io` + Let's Encrypt: **$0 USD**.

---

## 2. Especificación del Upgrade Visual para Codex (Repo #2 Solamente)

### Objetivo Principal: Escena Interactiva "Ciudad de Robots" en la Landing (`/`)
Transformar el fondo de la página de inscripción (`[ages_taller]`) en una **escena vectorial interactiva SVG + CSS/JS a 60fps** (cero librerías pesadas externas, cero imágenes pesadas) que reacciona dinámicamente al turno seleccionado:

#### Estados de la Escena (`data-scene="noon" | "morning" | "evening"`)
1. **Estado Neutral — Mediodía (`data-scene="noon"`, por defecto al cargar o al salir del hover):**
   - **Sol:** Posicionado exactamente **al centro-arriba** de la ciudad (`x ≈ 50%`), resplandor cálido moderado.
   - **Cielo:** Azul mediodía limpio y luminoso (gradiente celeste brillante → azul cielo suave), nubes suaves claras.
   - **Ciudad y Robots:** Edificios modernos amigables y 3–4 robots simpáticos estilo *Pequeños Inventores* (engranajes, antenas, paneles) visibles con colores vivos diurnos; luces nocturnas apagadas (`opacity: 0`).
2. **Hover / Focus en Grupo A — Turno Matutino (`data-scene="morning"`):**
   - **Sol:** Se desplaza suavemente **hacia la izquierda** (`translateX` + arco ascendente suave a la izquierda), tono más claro/dorado fresco de amanecer-mañana.
   - **Cielo:** Se vuelve **más claro y luminoso de mañana** (degradado celeste pastel muy claro → dorado suave en el horizonte izquierdo), atmósfera fresca y brillante.
   - **Ciudad y Robots:** Siluetas y detalles más claros y vibrantes; pequeña animación alegre en los robots (ej. leve pulso/saludo en antena).
3. **Hover / Focus en Grupo B — Turno Vespertino (`data-scene="evening"`):**
   - **Sol:** Se desplaza suavemente **hacia la derecha** descendiendo hacia el horizonte derecho (tono naranja-dorado cálido / ocultándose parcialmente).
   - **Cielo:** Se oscurece a **atardecer profundo / noche cálida** (gradiente azul marino profundo `#0f172a` → índigo `#1e1b4b` → acento ámbar tenue en horizonte derecho) y aparecen **estrellas sutiles** (`opacity: 0 → 0.85`).
   - **Luces encendidas:** Se encienden suavemente con brillo (`opacity` + `filter: drop-shadow`):
     - **Ojos, pantallas de pecho y puntas de antenas de los robots** (brillo cian `#38bdf8` y ámbar `#fbbf24`).
     - **Ventanas iluminadas de los edificios** de la ciudad (luz cálida `#fde68a`).
     - **Farolas / luces urbanas** al pie de la ciudad.

#### Reglas de Interacción (Desktop + Móvil + Video Demo)
- **Desktop (`hover` y teclado `focus-within`):**
  - `mouseenter` / `focusin` en la tarjeta del **Grupo A** (`[data-ages-group="A"]`) → activa `data-scene="morning"`.
  - `mouseenter` / `focusin` en la tarjeta del **Grupo B** (`[data-ages-group="B"]`) → activa `data-scene="evening"`.
  - `mouseleave` / `focusout` de las tarjetas → regresa suavemente a `data-scene="noon"` (a menos que el usuario haya fijado manualmente un modo con los botones táctiles).
- **Móvil / Touch y Control para Video Demo:**
  - Incluir una **barra discreta de 3 pills** cerca del Hero (ej. `☀️ Mañana` · `🌤️ Mediodía` · `🌙 Tarde`) con `aria-pressed="true|false"`.
  - En celular (donde no hay `hover`) permite probar los 3 estados con un toque; en desktop permite fijar un ambiente (o volver a automático al pulsar `Mediodía`).
- **Accesibilidad y Rendimiento:**
  - Transiciones suaves (`0.65s cubic-bezier(0.22, 1, 0.36, 1)`), usando solo propiedades aceleradas por GPU (`transform`, `opacity`, colores SVG/CSS).
  - Respetar `@media (prefers-reduced-motion: reduce)` reduciendo desplazamientos.
  - **Legibilidad garantizada en los 3 estados:** El contenedor de tarjetas (`Grupo A`, `Grupo B`) y el Hero deben mantener contraste WCAG AA tanto sobre cielo claro de mañana como sobre cielo oscuro de tarde (tarjetas con fondo blanco translúcido `rgba(255, 255, 255, 0.93)` + `backdrop-filter: blur(12px)`, texto oscuro nítido dentro de las tarjetas, y en el Hero ajustar contraste de texto/fondo según `data-scene`).

#### Archivos a Tocar en `ages-inscripciones` (y Criterios de Aceptación)
1. `wordpress-plugin/ages-inscripciones/includes/class-ages-workshop.php`:
   - Envolver la landing `[ages_taller]` en un contenedor con `data-scene="noon"`, renderizar el `<svg class="ages-city-svg" aria-hidden="true">` en capas limpias (`sky`, `stars`, `sun`, `clouds`, `skyline-back`, `skyline-front`, `windows`, `robots`, `robot-lights`), añadir `data-ages-group="A"` / `data-ages-group="B"` a cada `<article class="ages-group-card">`, y agregar los 3 botones táctiles discretos.
   - Registrar y encolar el nuevo script `ages-scene.js` antes de renderizar `[ages_taller]` (mismo patrón idempotente que `ages-dashboard.js` para temas de bloques WP 7.2!).
2. `wordpress-plugin/ages-inscripciones/assets/js/ages-scene.js`:
   - JS puro (ES5/ES6 sin build step), maneja `mouseenter`/`mouseleave`/`focusin`/`focusout` en `[data-ages-group]`, estado de botones táctiles (`aria-pressed`), y cero `innerHTML`.
3. `wordpress-plugin/ages-inscripciones/assets/css/ages-inscripciones.css`:
   - Estilos del fondo fijo/full-bleed de la ciudad detrás del contenido, transiciones de cielo/sol/luces de robots y contraste glassmorphism de tarjetas y Hero.
4. `wordpress-plugin/ages-inscripciones/ages-inscripciones.php`:
   - Subir versión a `1.2.0` (cache-buster CSS/JS).
5. `tests/test_ages_contract.py`:
   - Agregar `ages-scene.js` al check automático de `node --check` y seguridad XSS, y verificar que `data-scene` y `data-ages-group` estén presentes.

#### Mejoras Opcionales de Alto Impacto (Solo si sobra tiempo tras dejar la Landing 10/10)
- Añadir un pequeño ícono SVG de robot matutino/vespertino en el **Pase de Inscripción** (`PI-2026-A-XXX` / `PI-2026-B-XXX`).
- Animación sutil de pulso verde en la fila nueva del **Tablero Operativo** (`/tablero-ages/`) cuando entra una inscripción confirmada nueva durante el polling de 4 s.

---

## 3. Plugins, Apps y MCPs Recomendados para la App de ChatGPT / Codex (2026)

En la app de escritorio de ChatGPT (que integra Codex), las extensiones se instalan en **Settings → Plugins / Apps / MCPs** (o vía `/plugins` en Codex CLI). Instala **solo estos** para trabajar rápido y sin ruido:

| Prioridad | Plugin / MCP / App | Para qué sirve exactamente en este proyecto |
| :---: | :--- | :--- |
| **1 (Obligatorio)** | **Playwright MCP** (`microsoft/playwright-mcp`) o **Chrome DevTools MCP** | **Crítico para tu escena de Ciudad de Robots:** permite que Codex abra `https://ages-inscripciones.18-218-110-82.sslip.io/` en un navegador real, simule `hover` en Grupo A y Grupo B, tome capturas en desktop (1440×900) y móvil (390×844), y verifique visualmente que el sol se mueve, los robots prenden luces y el texto sigue 100% legible. |
| **2 (Obligatorio)** | **GitHub App / Plugin** | Clonar, revisar diffs, hacer commits y sincronizar `Hesquer/ages-inscripciones` desde tu otra computadora sin fricción. |
| **3 (Recomendado)** | **Context7 MCP** | Consultar documentación vigente de CSS SVG filters, WordPress 7.x / WooCommerce 11.x si surge algún detalle de hooks o estilos. |
| **4 (Opcional)** | **Figma Plugin** | Solo si quieres bocetar antes los robots en Figma; con SVG escrito directo en código + Playwright MCP para iterar visualmente no hace falta. |
| **No instalar ahora** | AWS MCP / Shopify / etc. | El backend AWS CDK (`bounty-wc-codi-gateway`) ya está desplegado, probado y congelado. No distraigas contexto en AWS. |

---

## 4. Prompt Listo para Copiar y Pegar en Codex (en tu otra computadora)

Cuando abras `ages-inscripciones` en Codex (con Playwright MCP o Chrome DevTools MCP activo), pégale exactamente esto:

> Lee `AGENTS.md` y `HANDOFF_CODEX.md` completos antes de editar nada.
>
> Tu tarea es implementar únicamente el **Upgrade Visual "Ciudad de Robots" (Sección 2 de `HANDOFF_CODEX.md`)** dentro de este repo (`ages-inscripciones`), sin tocar `bounty-wc-codi-gateway` ni romper ningún hook de pago CoDi/WooCommerce ni los 21 tests de contrato.
>
> Requisitos clave:
> 1. Fondo vectorial SVG interactivo en código + CSS/JS (`ages-scene.js`) en la landing `[ages_taller]`:
>    - Estado neutral (`noon`): ciudad con robots al mediodía y el sol al centro.
>    - Hover/focus en Grupo A (`morning`): sol se mueve suavemente a la izquierda y el cielo/escena se aclara a mañana luminosa.
>    - Hover/focus en Grupo B (`evening`): sol se mueve a la derecha, la escena se oscurece a atardecer/noche con estrellas sutiles y los robots + ventanas de la ciudad + farolas prenden sus luces con brillo.
>    - Al sacar el mouse regresa suave a mediodía + barra táctil discreta (`Mañana` / `Mediodía` / `Tarde`) para móvil y video.
> 2. Mantén excelente legibilidad y contraste en tarjetas y Hero en los 3 estados (desktop 1440×900 y móvil 390×844).
> 3. Sube versión a `1.2.0`, pasa `node --check`, `bash scripts/package_plugin.sh` y `pytest tests/test_ages_contract.py -v -W error`, despliega a Lightsail (`18.218.110.82`) y verifica visualmente los 3 estados con capturas en Playwright/Chrome DevTools antes de terminar.

---

## 5. Guía para Continuar en Otra Computadora y Entregar el Martes 15 Dic

### A. Clonar ambos repos privados en la otra computadora
```bash
gh auth login
gh repo clone Hesquer/ages-inscripciones
gh repo clone Hesquer/bounty-wc-codi-gateway
```

### B. Pasar la llave SSH de Lightsail de forma segura (NUNCA por Git)
Copia `~/.ssh/ages-wp-key.pem` de tu computadora actual a la otra (por USB, AirDrop o gestor de contraseñas) y fija permisos:
```bash
mkdir -p ~/.ssh && chmod 600 ~/.ssh/ages-wp-key.pem
```

### C. Checklist Final Antes del Martes 15 Dic (Meta: entregar antes de las 18:00 Hermosillo)
- [ ] **Rotar llave IAM de AWS** (`hackathon-cdk` en IAM → crear nueva Access Key y borrar la anterior que se pegó en el chat inicial).
- [ ] Verificar la Ciudad de Robots en vivo en desktop y móvil (`https://ages-inscripciones.18-218-110-82.sslip.io/`).
- [ ] Probar en **ventana incógnito**: `/` + checkout CoDi + `/tablero-ages/` con `jurado_ages` / `AgesDemo2026!`.
- [ ] **Grabar el video demo de ≤3:00 min** usando el guion en `demo-materials/submission-copy.md` (¡abre los primeros 15 segundos pasando el mouse de Grupo A a Grupo B para lucir la Ciudad de Robots encendiendo luces, luego paga QR y Push `$0.01 MXN` en vivo y muestra el Tablero AGES!).
- [ ] Cambiar visibilidad de `Hesquer/bounty-wc-codi-gateway` (y opcionalmente `Hesquer/ages-inscripciones`) a **Público** en GitHub si los vas a enlazar en `pey.build`.
- [ ] Subir entrega en `pey.build` copiando Descripción (403 palabras), Instrucciones (669 palabras) y Declaración desde `demo-materials/submission-copy.md`, marcando **Premio General + WordPress Bounty**.
- [ ] **Congelar despliegues** al cierre del 15 dic hasta el anuncio de ganadores (19 dic; mantener Lightsail vivo hasta el 31 ene 2027 si deseas difusión).
