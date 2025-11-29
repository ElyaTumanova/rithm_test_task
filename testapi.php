<?php

function my_fetch_simple_products_from_mock() {
  $url = 'https://04ef3a3a-ca21-49bd-a489-66b1f63ba0c7.mock.pstmn.io';

  $resp = wp_remote_get($url, [
    'timeout' => 15,
    'headers' => ['Accept' => 'application/json'],
  ]);

  if (is_wp_error($resp)) return new WP_Error('mock_http', $resp->get_error_message());

  $code = wp_remote_retrieve_response_code($resp);
  $body = wp_remote_retrieve_body($resp);

  if ($code < 200 || $code >= 300) {
    return new WP_Error('mock_http_code', "HTTP $code: " . substr($body, 0, 300));
  }

  $json = json_decode($body, true);
  if (!is_array($json) || !isset($json['products']) || !is_array($json['products'])) {
    return new WP_Error('mock_json_shape', 'Expected {"products":[...]}');
  }

  $clean = [];
  foreach ($json['products'] as $p) {
    $id = isset($p['id']) ? (int)$p['id'] : 0;
    if ($id <= 0) continue;

    $clean[] = [
      'id'        => $id,
      'price'     => isset($p['price']) ? (float)$p['price'] : null,
      'stock'     => isset($p['stock']) ? (int)$p['stock'] : null,
      'available' => isset($p['available']) ? (bool)$p['available'] : null,
    ];
  }

  return $clean;
}

function my_apply_updates_to_wc_by_id(array $items, bool $dry_run = true): array {
  if (!class_exists('WooCommerce')) {
    return ['updated' => 0, 'skipped' => count($items), 'errors' => ['WooCommerce not loaded']];
  }

  $updated = 0;
  $skipped = 0;
  $errors  = [];

  foreach ($items as $it) {
    $id = (int)$it['id'];
    $product = wc_get_product($id);

    if (!$product) {
      $skipped++;
      $errors[] = "Product not found id=$id";
      continue;
    }

    $payload = [];

    if ($it['price'] !== null) {
      // WooCommerce ожидает строку для цены
      $payload['regular_price'] = (string)$it['price'];
    }

    if ($it['stock'] !== null) {
      $qty = (int)$it['stock'];
      $payload['manage_stock'] = true;
      $payload['stock_quantity'] = $qty;

      $available = $it['available'];
      $in_stock = ($qty > 0) && ($available !== false);
      $payload['stock_status'] = $in_stock ? 'instock' : 'outofstock';
    } elseif ($it['available'] !== null) {
      // если stock не прислали, но прислали available
      $payload['stock_status'] = ($it['available'] === true) ? 'instock' : 'outofstock';
    }

    if (empty($payload)) {
      $skipped++;
      continue;
    }

    if ($dry_run) {
      // только логируем
      error_log('[WC SYNC DRY] id=' . $id . ' payload=' . wp_json_encode($payload));
      $updated++;
      continue;
    }

    // Применяем
    if (isset($payload['regular_price'])) {
      $product->set_regular_price($payload['regular_price']);
    }
    if (isset($payload['manage_stock'])) {
      $product->set_manage_stock((bool)$payload['manage_stock']);
    }
    if (array_key_exists('stock_quantity', $payload)) {
      $product->set_stock_quantity((int)$payload['stock_quantity']);
    }
    if (isset($payload['stock_status'])) {
      $product->set_stock_status($payload['stock_status']);
    }

    $product->save();
    $updated++;
  }

  return ['updated' => $updated, 'skipped' => $skipped, 'errors' => $errors];
}

/**
 * Ручной запуск из браузера:
 * /wp-admin/admin-ajax.php?action=wc_sync_from_mock&dry=1
 * /wp-admin/admin-ajax.php?action=wc_sync_from_mock (боевой запуск)
 */
add_action('wp_ajax_wc_sync_from_mock', function () {
  if (!current_user_can('manage_options')) {
    wp_send_json_error(['error' => 'forbidden'], 403);
  }

  $dry = isset($_GET['dry']) ? (bool)intval($_GET['dry']) : false;

  $items = my_fetch_simple_products_from_mock();
  if (is_wp_error($items)) {
    wp_send_json_error(['error' => $items->get_error_message()], 500);
  }

  $result = my_apply_updates_to_wc_by_id($items, $dry_run = $dry);

  wp_send_json_success([
    'dry_run' => $dry,
    'result' => $result,
  ]);
});


// 1) Планируем ежедневный запуск (один раз в день)
add_action('init', function () {
  if (!wp_next_scheduled('wc_sync_daily_from_mock')) {
    wp_schedule_event(time() + 60, 'daily', 'wc_sync_daily_from_mock');
  }
});

// 2) Снимаем задачу при уходе с темы
add_action('switch_theme', function () {
  wp_clear_scheduled_hook('wc_sync_daily_from_mock');
});

// 3) Что делать по расписанию
add_action('wc_sync_daily_from_mock', function () {
  $status_key = 'wc_sync_daily_from_mock_status';

  // Старт — сохраняем, что запуск начался
  update_option($status_key, [
    'last_started_at'  => time(),
    'last_finished_at' => null,
    'status'           => 'running',
    'result'           => null,
    'error'            => null,
  ], false);

  try {
    if (!class_exists('WooCommerce')) {
      $data = get_option($status_key, []);
      $data['status'] = 'failed';
      $data['error']  = 'WooCommerce not loaded';
      $data['last_finished_at'] = time();
      update_option($status_key, $data, false);
      return;
    }

    $items = my_fetch_simple_products_from_mock();
    if (is_wp_error($items)) {
      $data = get_option($status_key, []);
      $data['status'] = 'failed';
      $data['error']  = $items->get_error_message();
      $data['last_finished_at'] = time();
      update_option($status_key, $data, false);
      return;
    }

    $result = my_apply_updates_to_wc_by_id($items, false);

    // Финиш — сохраняем результат
    $data = get_option($status_key, []);
    $data['status'] = 'ok';
    $data['result'] = [
      'updated' => $result['updated'] ?? null,
      'skipped' => $result['skipped'] ?? null,
      // ограничим размер ошибок, чтобы не раздувать option
      'errors'  => array_slice(($result['errors'] ?? []), 0, 50),
    ];
    $data['error'] = null;
    $data['last_finished_at'] = time();
    update_option($status_key, $data, false);

  } catch (Throwable $e) {
    $data = get_option($status_key, []);
    $data['status'] = 'failed';
    $data['error']  = $e->getMessage();
    $data['last_finished_at'] = time();
    update_option($status_key, $data, false);
  }
});

///wp-admin/admin-ajax.php?action=wc_sync_daily_status
add_action('wp_ajax_wc_sync_daily_status', function () {
  if (!current_user_can('manage_options')) {
    wp_send_json_error(['error' => 'forbidden'], 403);
  }

  $hook = 'wc_sync_daily_from_mock';
  $next_ts = wp_next_scheduled($hook);
  $status = get_option('wc_sync_daily_from_mock_status', null);

  wp_send_json_success([
    'hook' => $hook,
    'next_run' => $next_ts ? [
      'timestamp' => (int)$next_ts,
      'local' => wp_date('Y-m-d H:i:s', (int)$next_ts),
      'relative' => human_time_diff(time(), (int)$next_ts) . ' from now',
    ] : null,
    'last' => $status ? [
      'last_started_at'  => $status['last_started_at'] ?? null,
      'last_started_local' => !empty($status['last_started_at']) ? wp_date('Y-m-d H:i:s', (int)$status['last_started_at']) : null,
      'last_finished_at' => $status['last_finished_at'] ?? null,
      'last_finished_local' => !empty($status['last_finished_at']) ? wp_date('Y-m-d H:i:s', (int)$status['last_finished_at']) : null,
      'status' => $status['status'] ?? null,   // running / ok / failed
      'result' => $status['result'] ?? null,   // updated/skipped/errors
      'error'  => $status['error'] ?? null,
    ] : null,
  ]);
});


//добавить кнопку “запланировать сейчас”
add_action('wp_ajax_wc_sync_daily_schedule_now', function () {
  if (!current_user_can('manage_options')) {
    wp_send_json_error(['error' => 'forbidden'], 403);
  }
  if (!wp_next_scheduled('wc_sync_daily_from_mock')) {
    wp_schedule_event(time() + 60, 'daily', 'wc_sync_daily_from_mock');
  }
  $next = wp_next_scheduled('wc_sync_daily_from_mock');
  wp_send_json_success(['next_run' => $next ? wp_date('Y-m-d H:i:s', (int)$next) : null]);
});

