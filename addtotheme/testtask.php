<?php
// ===== 1. Подключаем JS и пробрасываем данные =====
add_action( 'wp_enqueue_scripts', 'my_wc_product_scripts' );
function my_wc_product_scripts() {
    if ( ! is_product() ) {
        return;
    }

    global $post;
    if ( ! $post ) {
        return;
    };
    
    wp_enqueue_style(
        'my-wc-combinations',
        get_stylesheet_directory_uri() . '/css/my-wc-combinations.css',
        array(),
        '1.0'
    );

    wp_enqueue_script(
        'my-wc-combinations',
        get_stylesheet_directory_uri() . '/js/my-wc-combinations.js',
        array( 'jquery' ),
        '1.0',
        true
    );

    wp_localize_script( 'my-wc-combinations', 'MyWcProductData', array(
        'ajax_url'        => admin_url( 'admin-ajax.php' ),
        'nonce'           => wp_create_nonce( 'product_combinations_nonce' ),
        'product_id'      => (int) $post->ID,
        'currency_symbol' => get_woocommerce_currency_symbol(),
        'decimals'        => wc_get_price_decimals(),
        // базовый путь к картинкам комбинаций
        'images_base'     => trailingslashit( get_stylesheet_directory_uri() . '/images/combinations' ),
    ) );
}

// ===== 2. AJAX: получение данных из api-data.json с кешированием =====
add_action( 'wp_ajax_get_product_combinations', 'my_get_product_combinations' );
add_action( 'wp_ajax_nopriv_get_product_combinations', 'my_get_product_combinations' );

function my_get_product_combinations() {
    check_ajax_referer( 'product_combinations_nonce', 'nonce' );

    $product_id = isset( $_GET['product_id'] )
        ? (int) $_GET['product_id']
        : 0;

    if ( $product_id <= 0 ) {
        wp_send_json_error( array( 'message' => 'Bad product id' ) );
    }

    $transient_key = 'my_product_comb_' . $product_id;

    $data = get_transient( $transient_key );

    if ( false === $data ) {

        $file = ABSPATH . 'api-data.json';

        if ( ! file_exists( $file ) ) {
            wp_send_json_error( array( 'message' => 'api-data.json not found' ) );
        }

        $raw = file_get_contents( $file );
        if ( false === $raw ) {
            wp_send_json_error( array( 'message' => 'Read error' ) );
        }

        $json = json_decode( $raw, true );
        if ( json_last_error() !== JSON_ERROR_NONE ) {
            wp_send_json_error( array( 'message' => 'JSON decode error' ) );
        }

        $all_products = isset( $json['products'] ) && is_array( $json['products'] )
            ? $json['products']
            : array();

        if ( ! isset( $all_products[ $product_id ] ) ) {
            wp_send_json_error( array( 'message' => 'No data for this product' ) );
        }

        $data = $all_products[ $product_id ];

        // Кешируем на 10 минут
        set_transient( $transient_key, $data, 10 * MINUTE_IN_SECONDS );
    }

    wp_send_json_success( $data );
}

// ===== 3. Кастомный UI выбора цвета/размера на странице товара =====
add_action( 'woocommerce_before_add_to_cart_button', 'my_render_color_size_ui', 5 );
function my_render_color_size_ui() {
    global $product;
    if ( ! $product ) {
        return;
    }

    $colors = array(
        'red'    => '#ff0000',
        'yellow' => '#ffd800',
        'green'  => '#00b050',
    );

    $sizes = array( 'S', 'M', 'L' );

    ?>
    <div class="my-variants-wrapper" data-product-id="<?php echo esc_attr( $product->get_id() ); ?>">
        <div class="my-variant-row my-variant-row--colors">
            <div class="my-variant-label"><?php esc_html_e( 'Цвет', 'your-textdomain' ); ?>:</div>
            <div class="my-variant-options my-variant-options--colors">
                <?php foreach ( $colors as $slug => $color_code ) : ?>
                    <button
                        type="button"
                        class="my-color-option"
                        data-color="<?php echo esc_attr( $slug ); ?>"
                        style="background-color: <?php echo esc_attr( $color_code ); ?>;"
                        aria-label="<?php echo esc_attr( $slug ); ?>"
                    ></button>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="my-variant-row my-variant-row--sizes">
            <div class="my-variant-label"><?php esc_html_e( 'Размер', 'your-textdomain' ); ?>:</div>
            <div class="my-variant-options my-variant-options--sizes">
                <?php foreach ( $sizes as $size ) : ?>
                    <button
                        type="button"
                        class="my-size-option"
                        data-size="<?php echo esc_attr( $size ); ?>"
                    >
                        <?php echo esc_html( $size ); ?>
                    </button>
                <?php endforeach; ?>
            </div>
        </div>

        <input type="hidden" name="attribute_color" id="my-selected-color" value="">
        <input type="hidden" name="attribute_size" id="my-selected-size" value="">

        <div class="my-variant-stock"></div>
        <div class="my-variant-message" aria-live="polite"></div>
    </div>
    <?php
}

// ===== 4. Серверная валидация при добавлении в корзину =====
add_filter( 'woocommerce_add_to_cart_validation', 'my_validate_color_size_before_cart', 10, 3 );
function my_validate_color_size_before_cart( $passed, $product_id, $qty ) {

    $color = isset( $_REQUEST['attribute_color'] )
        ? sanitize_text_field( wp_unslash( $_REQUEST['attribute_color'] ) )
        : '';
    $size  = isset( $_REQUEST['attribute_size'] )
        ? sanitize_text_field( wp_unslash( $_REQUEST['attribute_size'] ) )
        : '';

    if ( ! $color || ! $size ) {
        wc_add_notice( __( 'Пожалуйста, выберите цвет и размер.', 'your-textdomain' ), 'error' );
        return false;
    }

    // Проверяем по API доступность комбинации
    $transient_key = 'my_product_comb_' . (int) $product_id;
    $data          = get_transient( $transient_key );

    if ( false === $data ) {
        // подгружаем как в AJAX
        $file = ABSPATH . 'api-data.json';

        if ( file_exists( $file ) ) {
            $raw  = file_get_contents( $file );
            $json = json_decode( $raw, true );
            if ( json_last_error() === JSON_ERROR_NONE && ! empty( $json['products'][ $product_id ] ) ) {
                $data = $json['products'][ $product_id ];
                set_transient( $transient_key, $data, 10 * MINUTE_IN_SECONDS );
            }
        }
    }

    if ( empty( $data['combinations'] ) || empty( $data['compatibility'] ) ) {
        return $passed;
    }

    $key  = $color . '_' . $size;
    $comb = isset( $data['combinations'][ $key ] ) ? $data['combinations'][ $key ] : null;

    // Совместимость цвета и размера
    $compatible_sizes = isset( $data['compatibility'][ $color ] ) ? (array) $data['compatibility'][ $color ] : array();
    if ( ! in_array( $size, $compatible_sizes, true ) ) {
        wc_add_notice( __( 'Эта комбинация цвета и размера недоступна.', 'your-textdomain' ), 'error' );
        return false;
    }

    if ( ! $comb || empty( $comb['available'] ) || ( isset( $comb['stock'] ) && (int) $comb['stock'] < 1 ) ) {
        wc_add_notice( __( 'Товара нет в наличии в выбранной комбинации.', 'your-textdomain' ), 'error' );
        return false;
    }

    return $passed;
}

// ===== 5. Сохраняем данные комбинации (цвет/размер/цена) в cart item =====
add_filter( 'woocommerce_add_cart_item_data', 'my_store_combination_in_cart_item', 10, 3 );
function my_store_combination_in_cart_item( $cart_item_data, $product_id, $variation_id ) {

    $color = isset( $_REQUEST['attribute_color'] )
        ? sanitize_text_field( wp_unslash( $_REQUEST['attribute_color'] ) )
        : '';
    $size  = isset( $_REQUEST['attribute_size'] )
        ? sanitize_text_field( wp_unslash( $_REQUEST['attribute_size'] ) )
        : '';

    if ( ! $color || ! $size ) {
        return $cart_item_data;
    }

    $transient_key = 'my_product_comb_' . (int) $product_id;
    $data          = get_transient( $transient_key );

    if ( false === $data ) {
        $file = ABSPATH . 'api-data.json';
        if ( file_exists( $file ) ) {
            $raw  = file_get_contents( $file );
            $json = json_decode( $raw, true );
            if ( json_last_error() === JSON_ERROR_NONE && ! empty( $json['products'][ $product_id ] ) ) {
                $data = $json['products'][ $product_id ];
                set_transient( $transient_key, $data, 10 * MINUTE_IN_SECONDS );
            }
        }
    }

    if ( empty( $data['combinations'] ) ) {
        return $cart_item_data;
    }

    $key  = $color . '_' . $size;
    $comb = isset( $data['combinations'][ $key ] ) ? $data['combinations'][ $key ] : null;

    if ( ! $comb || empty( $comb['available'] ) ) {
        return $cart_item_data;
    }

    if ( isset( $comb['price'] ) ) {
        $cart_item_data['my_combination'] = array(
            'color' => $color,
            'size'  => $size,
            'price' => (float) $comb['price'],
        );
    }

    return $cart_item_data;
}

// ===== 6. Применяем цену комбинации в корзине и заказе =====
add_action( 'woocommerce_before_calculate_totals', 'my_apply_combination_price_to_cart', 20, 1 );
function my_apply_combination_price_to_cart( $cart ) {
    if ( is_admin() && ! defined( 'DOING_AJAX' ) ) {
        return;
    }

    if ( empty( $cart ) || ! is_a( $cart, 'WC_Cart' ) ) {
        return;
    }

    foreach ( $cart->get_cart() as $cart_item_key => $cart_item ) {
        if ( empty( $cart_item['my_combination'] ) || empty( $cart_item['my_combination']['price'] ) ) {
            continue;
        }

        $price = (float) $cart_item['my_combination']['price'];

        if ( isset( $cart_item['data'] ) && is_a( $cart_item['data'], 'WC_Product' ) ) {
            $cart_item['data']->set_price( $price );
        }
    }
}
