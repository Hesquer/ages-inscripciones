"""Static, security, HPOS, packaging, and Task 4 contract tests for ages-inscripciones."""

from __future__ import annotations

import pathlib
import re
import subprocess
import zipfile

import pytest

REPO_ROOT = pathlib.Path(__file__).resolve().parent.parent
PLUGIN_DIR = REPO_ROOT / "wordpress-plugin" / "ages-inscripciones"
INCLUDES_DIR = PLUGIN_DIR / "includes"
JS_DIR = PLUGIN_DIR / "assets" / "js"
CSS_DIR = PLUGIN_DIR / "assets" / "css"
PACKAGE_SCRIPT = REPO_ROOT / "scripts" / "package_plugin.sh"
DIST_ZIP = REPO_ROOT / "dist" / "ages-inscripciones.zip"

PHP_FILES = [
    PLUGIN_DIR / "ages-inscripciones.php",
    INCLUDES_DIR / "class-ages-seeder.php",
    INCLUDES_DIR / "class-ages-reservation.php",
    INCLUDES_DIR / "class-ages-workshop.php",
    INCLUDES_DIR / "class-ages-dashboard.php",
]

JS_FILES = [
    JS_DIR / "ages-dashboard.js",
    JS_DIR / "ages-scene.js",
    JS_DIR / "ages-thankyou-pass.js",
]


def read_text(path: pathlib.Path) -> str:
    return path.read_text(encoding="utf-8")


def scan_php_delimiters(source: str, filename: str) -> None:
    """Scan PHP/HTML interleaved source and assert balanced quotes, comments, and brackets."""
    i = 0
    n = len(source)
    in_php = False
    stack: list[tuple[str, int]] = []
    matching = {")": "(", "]": "[", "}": "{"}
    line = 1

    while i < n:
        ch = source[i]
        if ch == "\n":
            line += 1

        if not in_php:
            if source.startswith("<?php", i):
                in_php = True
                i += 5
                continue
            if source.startswith("<?=", i):
                in_php = True
                i += 3
                continue
            if source.startswith("<?", i) and not source.startswith("<?xml", i):
                raise AssertionError(f"{filename}:{line}: Disallowed PHP short open tag")
            i += 1
            continue

        # Inside PHP mode
        if source.startswith("?>", i):
            in_php = False
            i += 2
            continue

        if source.startswith("//", i) or ch == "#":
            while i < n and source[i] != "\n" and not source.startswith("?>", i):
                i += 1
            continue

        if source.startswith("/*", i):
            end = source.find("*/", i + 2)
            if end == -1:
                raise AssertionError(f"{filename}:{line}: Unclosed block comment")
            line += source[i : end + 2].count("\n")
            i = end + 2
            continue

        if ch in ("'", '"'):
            quote = ch
            start_line = line
            i += 1
            closed = False
            while i < n:
                cur = source[i]
                if cur == "\n":
                    line += 1
                if cur == "\\":
                    i += 2
                    continue
                if cur == quote:
                    i += 1
                    closed = True
                    break
                i += 1
            if not closed:
                raise AssertionError(f"{filename}:{start_line}: Unclosed {quote} string")
            continue

        if ch in ("(", "[", "{"):
            stack.append((ch, line))
        elif ch in (")", "]", "}"):
            if not stack:
                raise AssertionError(f"{filename}:{line}: Unexpected closing '{ch}'")
            top, top_line = stack.pop()
            if matching[ch] != top:
                raise AssertionError(
                    f"{filename}:{line}: Mismatched '{ch}' for '{top}' opened at line {top_line}"
                )

        i += 1

    if stack:
        top, top_line = stack[-1]
        raise AssertionError(f"{filename}:{top_line}: Unclosed '{top}' at EOF")


def test_required_files_exist() -> None:
    expected = [
        REPO_ROOT / ".gitignore",
        REPO_ROOT / "README.md",
        PACKAGE_SCRIPT,
        *PHP_FILES,
        *JS_FILES,
        CSS_DIR / "ages-inscripciones.css",
    ]
    for path in expected:
        assert path.is_file(), f"Missing required file: {path}"
    assert (REPO_ROOT / ".git").is_dir(), "ages-inscripciones must be an independent Git repository"


@pytest.mark.parametrize("php_path", PHP_FILES, ids=lambda p: p.name)
def test_php_syntax_delimiters_and_abspath_guard(php_path: pathlib.Path) -> None:
    content = read_text(php_path)
    assert content.startswith("<?php"), f"{php_path.name} must start with <?php"
    assert "defined( 'ABSPATH' )" in content, f"{php_path.name} must guard direct ABSPATH access"
    scan_php_delimiters(content, php_path.name)


@pytest.mark.parametrize("php_path", PHP_FILES, ids=lambda p: p.name)
def test_hpos_compatibility_and_no_legacy_post_meta(php_path: pathlib.Path) -> None:
    content = read_text(php_path)
    forbidden = [
        "get_post_meta(",
        "update_post_meta(",
        "add_post_meta(",
        "delete_post_meta(",
        "WP_Query",
    ]
    for fn in forbidden:
        assert fn not in content, f"{php_path.name} uses non-HPOS helper {fn}"
    assert not re.search(r"['\"]shop_order['\"]", content), (
        f"{php_path.name} references legacy 'shop_order' post type directly"
    )


def test_entrypoint_declares_hpos_and_loads_classes() -> None:
    entry = read_text(PLUGIN_DIR / "ages-inscripciones.php")
    assert "declare_compatibility( 'custom_order_tables', __FILE__, true )" in entry
    assert "register_activation_hook" in entry
    assert "register_deactivation_hook" in entry
    for cls in ("AGES_Seeder", "AGES_Reservation", "AGES_Workshop", "AGES_Dashboard"):
        assert cls in entry


def test_seeder_defaults_pages_roles_and_classic_checkout() -> None:
    seeder = read_text(INCLUDES_DIR / "class-ages-seeder.php")
    entry = read_text(PLUGIN_DIR / "ages-inscripciones.php")
    combined = entry + "\n" + seeder

    for expected in (
        "define( 'AGES_WORKSHOP_NAME', 'Pequeños Inventores' );",
        "AGES-PI-GPO-A",
        "AGES-PI-GPO-B",
        "Pequeños Inventores — Grupo A (Sabatino Matutino 9:00–12:00 h)",
        "Pequeños Inventores — Grupo B (Sabatino Vespertino 15:00–18:00 h)",
        "Sabatino Matutino · 9:00 a 12:00 h",
        "Sabatino Vespertino · 15:00 a 18:00 h",
        "Kit Inventor Estándar (1 por lugar)",
        "_ages_regular_ref_price",
        "_ages_group_code",
        "_ages_schedule",
        "_ages_kit_name",
        "set_sold_individually( true )",
        "pequenos-inventores",
        "[ages_taller]",
        "tablero-ages",
        "[ages_tablero]",
        "[woocommerce_checkout]",
        "ages_reviewer",
        "view_ages_dashboard",
        "woocommerce_hold_stock_minutes",
        "woocommerce_default_country",
        "15",
        "0.01",
        "650",
    ):
        assert expected in combined, f"Missing expected seeder literal: {expected}"


def test_reservation_cron_and_grace_window() -> None:
    reservation = read_text(INCLUDES_DIR / "class-ages-reservation.php")
    entry = read_text(PLUGIN_DIR / "ages-inscripciones.php")
    combined = entry + "\n" + reservation

    for expected in (
        "ages_every_two_minutes",
        "120",
        "ages_release_expired_reservations",
        "wc_get_orders",
        "_codi_expires_at",
        "AGES_RESERVATION_GRACE_SECONDS",
        "90",
        "Reserva temporal expirada — cupo liberado automáticamente.",
        "wc_maybe_increase_stock_levels",
    ):
        assert expected in combined, f"Missing expected reservation literal: {expected}"


def test_workshop_checkout_hooks_folios_and_task4_contract() -> None:
    workshop = read_text(INCLUDES_DIR / "class-ages-workshop.php")

    # Show the real charge and data warning once, before entering any information.
    notice = "Entorno de demostración. Utiliza datos ficticios. El pago de $0.01 MXN mediante CoDi es real."
    assert workshop.count(notice) == 1
    assert notice in workshop.split("function render_checkout_demo_notice()", 1)[1].split("function filter_checkout_fields", 1)[0]
    assert "Demo pública" not in workshop
    assert "Datos de inscripción" in workshop

    # Direct enrollment + checkout fields + simplified billing fields
    for field in (
        "ages_enroll_sku",
        "ages_tutor_name",
        "ages_child_name",
        "ages_child_age",
        "ages_notes",
        "billing_address_1",
        "billing_city",
        "billing_postcode",
        "billing_state",
        "billing_country",
        "billing_company",
        "billing_last_name",
        "_ages_tutor_name",
        "_ages_child_name",
        "_ages_child_age",
        "_ages_notes",
        "_ages_folio",
        "_ages_confirmed_at",
    ):
        assert field in workshop, f"Missing workshop field/meta: {field}"

    # Task 4 hooks & filter contract + WooCommerce pre-validation country defaults
    for hook in (
        "codi_gw_payment_confirmed",
        "codi_gw_payment_review_required",
        "woocommerce_order_status_processing",
        "codi_gw_order_status_response",
        "woocommerce_thankyou",
        "woocommerce_checkout_posted_data",
        "default_checkout_billing_country",
        "get_base_country",
    ):
        assert hook in workshop, f"Missing hook integration: {hook}"

    # Folio format & atomic increment
    assert "PI-2026-%s-%03d" in workshop
    assert "$wpdb" in workshop
    assert "LAST_INSERT_ID" in workshop

    # Response keys consumed by codi-checkout-poll.js & ages-thankyou-pass.js
    for key in ("'folio'", "'groupName'", "'childName'", "'tutorName'", "'schedule'"):
        assert key in workshop, f"Missing order-status filter key: {key}"


def test_dashboard_rest_security_headers_and_review_codes() -> None:
    dashboard = read_text(INCLUDES_DIR / "class-ages-dashboard.php")

    for expected in (
        "ages/v1",
        "/dashboard",
        "AGES_DASHBOARD_CAP",
        "is_user_logged_in()",
        "current_user_can( AGES_DASHBOARD_CAP )",
        "Cache-Control",
        "no-store, no-cache, must-revalidate, max-age=0",
        "Pragma",
        "no-cache",
        "wc_get_orders",
        "_codi_charge_id",
        "_codi_mode",
        "_codi_num_ref",
        "_codi_expires_at",
        "_codi_transaction_id",
        "_codi_needs_review",
        "_codi_review_reason",
        "AMOUNT_MISMATCH",
        "REFERENCE_MISMATCH",
        "PAID_AFTER_EXPIRATION",
        "DUPLICATE_PAYMENT_ON_QR",
        "PAID_ON_CANCELLED_ORDER",
        "4000",
        "html_entity_decode",
        "esc_url_raw",
    ):
        assert expected in dashboard, f"Missing dashboard requirement: {expected}"


@pytest.mark.parametrize("js_path", JS_FILES, ids=lambda p: p.name)
def test_js_node_syntax_check_and_xss_safety(js_path: pathlib.Path) -> None:
    res = subprocess.run(
        ["node", "--check", str(js_path)],
        capture_output=True,
        text=True,
        check=False,
    )
    assert res.returncode == 0, f"node --check failed for {js_path.name}: {res.stderr}"

    source = read_text(js_path)
    for unsafe_sink in ("innerHTML", "outerHTML", "insertAdjacentHTML", "document.write", "eval("):
        assert unsafe_sink not in source, f"Unsafe DOM sink '{unsafe_sink}' found in {js_path.name}"
    if js_path.name != "ages-scene.js":  # The city renders no dynamic text.
        assert "textContent" in source, f"{js_path.name} must populate dynamic fields via textContent"


def test_workshop_city_scene() -> None:
    workshop = read_text(INCLUDES_DIR / "class-ages-workshop.php")
    assert 'data-scene="noon"' in workshop
    assert 'data-ages-group="<?php echo esc_attr( $code ); ?>"' in workshop
    assert 'class="ages-city-svg" aria-hidden="true"' in workshop
    assert "wp_script_is( 'ages-scene', 'registered' )" in workshop
    assert "wp_enqueue_script( 'ages-scene' )" in workshop
    assert "ages-scene-controls" not in workshop
    scene = read_text(JS_DIR / "ages-scene.js")
    assert "transitionend" in scene
    assert "offset-distance" in scene
    assert "ages-lit" in scene


def test_order_city_uses_order_group_outside_live_pass() -> None:
    workshop = read_text(INCLUDES_DIR / "class-ages-workshop.php")
    render = workshop.split("function output_enrollment_pass(", 1)[1].split(
        "function render_admin_order_enrollment_meta(", 1
    )[0]
    assert "get_cart_group_info" not in render
    assert render.index("self::resolve_order_group_info( $order )") < render.index(
        "self::render_group_city( $group_info['group_code'] )"
    ) < render.index('id="ages-pass-waiting"')
    assert "class=\"ages-checkout-city no-print\"" in workshop
    assert "'B' === $group_code ? 'evening' : 'morning'" in workshop


def test_dashboard_summary_and_filters() -> None:
    dashboard = read_text(INCLUDES_DIR / "class-ages-dashboard.php")
    script = read_text(JS_DIR / "ages-dashboard.js")
    for key in ("ages-search", "ages-group-filter", "ages-status-filter", "ages-revenue", "ages-occupancy"):
        assert key in dashboard and key in script
    assert "$order->get_total_refunded()" in dashboard
    assert "$order->get_payment_method()" in dashboard
    assert "ages-new-confirmation" in script


def test_enrollment_steps_and_metadata() -> None:
    entry = read_text(PLUGIN_DIR / "ages-inscripciones.php")
    workshop = read_text(INCLUDES_DIR / "class-ages-workshop.php")
    assert "pre_get_document_title" in entry
    assert "assets/ages.svg" in entry
    assert "render_steps( 1 )" in workshop
    assert "render_steps( 2 )" in workshop
    assert "render_steps( $is_confirmed ? 4 : 3 )" in workshop


def test_block_theme_order_confirmation_card_and_steps_support() -> None:
    css = read_text(CSS_DIR / "ages-inscripciones.css")
    pass_js = read_text(JS_DIR / "ages-thankyou-pass.js")

    # Block-theme WooCommerce order-received renders blocks directly inside main.wp-block-group
    # without a classic .woocommerce-order wrapper; CSS must paint a solid card surface so
    # text and summary tables never blend into the fixed Robot City backdrop.
    block_selector = (
        "body.ages-page-checkout.woocommerce-order-received "
        "main.wp-block-group:has(.ages-checkout-city):not(:has(.woocommerce-order))"
    )
    assert block_selector in css, "Missing block-theme order-received card selector in CSS"
    assert css.count(block_selector) >= 2, (
        "Expected both desktop and <=960px mobile rules for block-theme order-received card"
    )
    assert "main.wp-block-group" in pass_js, (
        "ages-thankyou-pass.js must hoist .ages-steps into main.wp-block-group on block themes"
    )


def test_js_contract_details() -> None:
    dash_js = read_text(JS_DIR / "ages-dashboard.js")
    assert "X-WP-Nonce" in dash_js
    assert "no-store" in dash_js
    assert "4000" in dash_js

    pass_js = read_text(JS_DIR / "ages-thankyou-pass.js")
    assert "codiGwPaymentConfirmed" in pass_js
    assert "codiGwPaymentReviewRequired" in pass_js
    assert "preventDefault" in pass_js
    for key in ("detail.folio", "detail.groupName", "detail.childName", "detail.tutorName", "detail.schedule"):
        assert key in pass_js, f"Missing event detail binding {key} in ages-thankyou-pass.js"


def test_upstream_meta_alignment_across_plugin() -> None:
    all_php = "\n".join(read_text(p) for p in PHP_FILES)
    upstream_metas = (
        "_codi_charge_id",
        "_codi_mode",
        "_codi_num_ref",
        "_codi_expires_at",
        "_codi_transaction_id",
        "_codi_needs_review",
        "_codi_review_reason",
    )
    for meta_key in upstream_metas:
        assert meta_key in all_php, f"Expected upstream meta key {meta_key} not found in plugin"


def test_package_plugin_zip_builds_cleanly() -> None:
    res = subprocess.run(
        ["bash", str(PACKAGE_SCRIPT)],
        cwd=str(REPO_ROOT),
        capture_output=True,
        text=True,
        check=False,
    )
    assert res.returncode == 0, f"package_plugin.sh failed: {res.stderr}\n{res.stdout}"
    assert DIST_ZIP.is_file(), "dist/ages-inscripciones.zip was not created"

    with zipfile.ZipFile(DIST_ZIP, "r") as zf:
        names = set(zf.namelist())

    expected_members = {
        "ages-inscripciones/ages-inscripciones.php",
        "ages-inscripciones/includes/class-ages-seeder.php",
        "ages-inscripciones/includes/class-ages-reservation.php",
        "ages-inscripciones/includes/class-ages-workshop.php",
        "ages-inscripciones/includes/class-ages-dashboard.php",
        "ages-inscripciones/assets/ages.svg",
        "ages-inscripciones/assets/js/ages-dashboard.js",
        "ages-inscripciones/assets/js/ages-scene.js",
        "ages-inscripciones/assets/js/ages-thankyou-pass.js",
        "ages-inscripciones/assets/css/ages-inscripciones.css",
    }
    missing = expected_members - names
    assert not missing, f"Missing files in plugin ZIP: {sorted(missing)}"

    for member in names:
        assert not re.search(r"(\.git/|\.DS_Store|__pycache__|\.pyc$)", member), (
            f"Unexpected artifact inside ZIP: {member}"
        )
