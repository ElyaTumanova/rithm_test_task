document.addEventListener('DOMContentLoaded', () => {
    if (typeof MyWcProductData === 'undefined') return;

    const productId = Number.parseInt(MyWcProductData.product_id, 10);
    if (!productId) return;

    let combinationsData = null;
    let currentColor = null;
    let currentSize = null;

    const wrapper = document.querySelector(`.my-variants-wrapper[data-product-id="${productId}"]`);
    if (!wrapper) return;

    const colorButtons = wrapper.querySelectorAll('.my-color-option');
    const sizeButtons = wrapper.querySelectorAll('.my-size-option');
    const stockBox = wrapper.querySelector('.my-variant-stock');
    const messageBox = wrapper.querySelector('.my-variant-message');
    const hiddenColor = document.getElementById('my-selected-color');
    const hiddenSize = document.getElementById('my-selected-size');
    const addToCartBtn = document.querySelector('form.cart button[type="submit"]');

    // Основная цена
    const priceEl = document.querySelector('.wc-block-components-product-price');

    // Основное изображение товара (главное в галерее или просто wp-post-image)
    const galleryImageEl =
        document.querySelector('.woocommerce-product-gallery__image img');

    // Убираем srcset/sizes у главного изображения, чтобы не мешал подстановке (упрощенный подход, так как в JSON одно изображение комбинации)
    if (galleryImageEl) {
        galleryImageEl.removeAttribute('srcset');
        galleryImageEl.removeAttribute('sizes');
    }

    const basePriceHtml = priceEl ? priceEl.innerHTML : '';
    const baseGallerySrc = galleryImageEl ? galleryImageEl.getAttribute('src') : '';

    const formatPrice = (num) => {
        const value = Number(num || 0);
        const decimals = Number.parseInt(MyWcProductData.decimals || 0, 10);
        const parts = value.toFixed(decimals).split('.');

        // разделяем тысячные пробелами
        parts[0] = parts[0].replace(/\B(?=(\d{3})+(?!\d))/g, ' ');

        const formatted = parts.join(decimals > 0 ? ',' : '');
        return `${formatted} ${MyWcProductData.currency_symbol}`;
    };

    const setMessage = (text) => {
        if (!messageBox) return;
        messageBox.textContent = text || '';
    };

    const setStock = (text) => {
        if (!stockBox) return;
        stockBox.textContent = text || '';
    };

    const disableAddToCart = (disabled) => {
        if (!addToCartBtn) return;
        addToCartBtn.disabled = disabled;
        addToCartBtn.classList.toggle('disabled', disabled);
    };

    const resetView = () => {
        if (priceEl) {
            priceEl.innerHTML = basePriceHtml;
        }
        if (galleryImageEl && baseGallerySrc) {
            galleryImageEl.setAttribute('src', baseGallerySrc);
            galleryImageEl.removeAttribute('srcset');
            galleryImageEl.removeAttribute('sizes');
        }
        setStock('');
        setMessage('');
        disableAddToCart(true);
    };

    const updateSizesState = () => {
        if (!combinationsData || !combinationsData.compatibility) return;
    
        const comp = combinationsData.compatibility;
        const combs = combinationsData.combinations || {};
    
        sizeButtons.forEach((btn) => {
            const size = btn.dataset.size;
    
            // всегда сначала очищаем состояния
            btn.classList.remove('inactive');
    
            if (!currentColor) return;
    
            // 1) несовместимый размер → inactive
            const allowedSizes = comp[currentColor] || [];
            if (!allowedSizes.includes(size)) {
                btn.classList.add('inactive');
                return;
            }
    
            // 2) комбинации нет → inactive
            const key = `${currentColor}_${size}`;
            const comb = combs[key];
            if (!comb) {
                btn.classList.add('inactive');
                return;
            }
    
            // 3) комбинация есть, но available=false → inactive
            if (!comb.available) {
                btn.classList.add('inactive');
                return;
            }
    
            // 4) stock известен и <=0 → inactive
            if (typeof comb.stock !== 'undefined' && Number(comb.stock) <= 0) {
                btn.classList.add('inactive');
                return;
            }
    
            // если мы дошли сюда → размер доступен
        });
    };
    
    const updateColorsState = () => {
        if (!combinationsData || !combinationsData.compatibility) return;
    
        const comp = combinationsData.compatibility;
        const combs = combinationsData.combinations || {};
    
        colorButtons.forEach((btn) => {
            const color = btn.dataset.color;
    
            // очищаем состояние
            btn.classList.remove('inactive');
    
            // если в compatibility цвет вообще не описан — считаем, что нет доступных комбинаций
            const allowedSizes = comp[color] || [];
            if (!allowedSizes.length) {
                btn.classList.add('inactive');
                return;
            }
    
            // проверяем, есть ли ХОТЯ БЫ ОДНА комбинация с этим цветом, которая:
            // - существует в combinations
            // - available = true
            // - stock не задан или > 0
            let hasAvailable = false;
    
            for (const size of allowedSizes) {
                const key = `${color}_${size}`;
                const comb = combs[key];
                if (!comb) continue;
                if (!comb.available) continue;
                if (typeof comb.stock !== 'undefined' && Number(comb.stock) <= 0) continue;
    
                hasAvailable = true;
                break;
            }
    
            if (!hasAvailable) {
                btn.classList.add('inactive');
            }
        });
    };

    const applyCombinationImage = (imagePath) => {
        if (!imagePath || !galleryImageEl) return;

        let src = imagePath;
        if (!src.startsWith('http://') && !src.startsWith('https://')) {
            src = MyWcProductData.images_base + src;
        }

        galleryImageEl.setAttribute('src', src);
        // На всякий случай ещё раз убираем srcset/sizes
        galleryImageEl.removeAttribute('srcset');
        galleryImageEl.removeAttribute('sizes');
    };

    const updateCombinationView = () => {
        if (!currentColor || !currentSize || !combinationsData) {
            resetView();
            return;
        }
    
        const key = `${currentColor}_${currentSize}`;
        const comb = combinationsData.combinations && combinationsData.combinations[key]
            ? combinationsData.combinations[key]
            : null;
    
        // --- Единое поведение для случая "комбинация недоступна" И "нет в наличии" ---
        // 1) комбинации нет в JSON
        // 2) available = false
        // 3) stock задан и <= 0
        const noStock =
            comb &&
            typeof comb.stock !== 'undefined' &&
            Number(comb.stock) <= 0;
    
        const notAvailable =
            !comb ||
            !comb.available ||
            noStock;
    
        if (notAvailable) {
            // Сбрасываем цену/картинку на базовые
            resetView();
            // Явно выводим статус
            setMessage('Товара нет в наличии.');
            // Кнопка "В корзину" уже блокируется в resetView()
            return;
        }
    
        // --- Дальше идём только для реально доступной и имеющейся комбинации ---
    
        // Цена
        if (priceEl && typeof comb.price !== 'undefined') {
            priceEl.innerHTML = formatPrice(comb.price);
        }
    
        // Картинка комбинации
        if (comb.image) {
            applyCombinationImage(comb.image);
        } else if (galleryImageEl && baseGallerySrc) {
            galleryImageEl.setAttribute('src', baseGallerySrc);
            galleryImageEl.removeAttribute('srcset');
            galleryImageEl.removeAttribute('sizes');
        }
    
        // Остатки (уже точно > 0, если поле есть)
        if (typeof comb.stock !== 'undefined') {
            const stockNum = Number(comb.stock);
            const stockTxt = `В наличии: ${stockNum} шт.`;
            setStock(stockTxt);
        } else {
            setStock('');
        }
    
        setMessage('');
        disableAddToCart(false);
    };
    
    const clearSelection = () => {
        // сбрасываем выбранные значения
        currentColor = null;
        currentSize = null;
    
        if (hiddenColor) hiddenColor.value = '';
        if (hiddenSize) hiddenSize.value = '';
    
        // убираем активные/неактивные состояния с кнопок
        colorButtons.forEach((b) => b.classList.remove('active'));
        sizeButtons.forEach((b) => b.classList.remove('active', 'inactive'));
    
        // сбрасываем визуальное состояние товара
        resetView();
    
        // очищаем сообщения
        setMessage('');
        setStock('');
    };

    // Клик по цветам
    colorButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            // клик по цвету, у которого нет ни одной доступной комбинации
            if (btn.classList.contains('inactive')) {
                // снимаем активность со всех цветов
                colorButtons.forEach((b) => b.classList.remove('active'));
    
                // сбрасываем выбранный цвет
                currentColor = null;
                if (hiddenColor) {
                    hiddenColor.value = '';
                }
    
                // сбрасываем выбранный размер
                currentSize = null;
                if (hiddenSize) {
                    hiddenSize.value = '';
                }
                 // делаем ВСЕ размеры неактивными
                sizeButtons.forEach((b) => {
                    b.classList.remove('active');
                    b.classList.add('inactive');
                });
    
                // возвращаем базовую цену/картинку/кнопку
                resetView();
    
                // показываем сообщение
                setMessage('Товара нет в наличии в этом цвете.');
                return;
            }
    
            // нормальный выбор цвета
            setMessage('');
    
            colorButtons.forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');
    
            currentColor = btn.dataset.color || null;
            if (hiddenColor) {
                hiddenColor.value = currentColor || '';
            }
    
            // сбрасываем выбранный размер
            currentSize = null;
            if (hiddenSize) {
                hiddenSize.value = '';
            }
            sizeButtons.forEach((b) => b.classList.remove('active'));
    
            // обновляем доступность размеров и отображение комбинации
            updateSizesState();
            updateCombinationView();
        });
    });

    // Клик по размерам
    sizeButtons.forEach((btn) => {
        btn.addEventListener('click', () => {
            if (btn.classList.contains('disabled')) return;
            if (!currentColor) {
                setMessage('Сначала выберите цвет.');
                return;
            }
            console.log(btn)

            sizeButtons.forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');

            currentSize = btn.dataset.size || null;
            if (hiddenSize) {
                hiddenSize.value = currentSize || '';
            }

            updateCombinationView();
        });
    });

    // Изначально блокируем "В корзину"
    disableAddToCart(true);

    // AJAX к admin-ajax.php
    const url = new URL(MyWcProductData.ajax_url, window.location.origin);
    url.search = new URLSearchParams({
        action: 'get_product_combinations',
        nonce: MyWcProductData.nonce,
        product_id: productId
    }).toString();

    fetch(url.toString(), {
        method: 'GET',
        credentials: 'same-origin'
    })
        .then((response) => response.json())
        .then((resp) => {
            if (!resp || !resp.success) {
                if (window.console) {
                    console.warn('No combinations data', resp);
                }
                return;
            }
            combinationsData = resp.data;
            console.log(combinationsData);
            updateColorsState();
            updateSizesState();
            resetView();
            
            const params = new URLSearchParams(window.location.search);
            if (params.has('add-to-cart') || params.has('added-to-cart')) {
                clearSelection();
    
                // убираем служебные параметры из URL, чтобы F5 не пересылал их снова
                params.delete('add-to-cart');
                params.delete('added-to-cart');
    
                const newQuery = params.toString();
                const newUrl =
                    window.location.pathname +
                    (newQuery ? `?${newQuery}` : '') +
                    window.location.hash;
    
                window.history.replaceState({}, '', newUrl);
            }
        })
        .catch((error) => {
            if (window.console) {
                console.error('AJAX error get_product_combinations', error);
            }
        });
        
    window.addEventListener('pageshow', (event) => {
        // если страница загружена из bfcache (возврат назад)
        if (event.persisted) {
            clearSelection();
        }
    });
});


