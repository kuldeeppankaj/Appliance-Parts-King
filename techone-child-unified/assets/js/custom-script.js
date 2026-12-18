/**
 * Unified child theme — front-end chrome behaviours.
 *
 * Merged from the two former child-theme copies (mSupply + Encompass),
 * de-duplicated. Presentation only — no supplier API calls.
 *
 * Sections:
 *   1. Product quantity max validation        (was: mSupply custom-script.js)
 *   2. Notify-me (back-in-stock) popup          (was: mSupply custom-script.js)
 *   3. Mini-cart hover                          (was: Encompass custom-script.js)
 *   4. Client-side list pagination + search     (was: Encompass custom-script.js)
 *   5. Header social icon fix (twitter -> x)     (was: Encompass custom-script.js)
 *   6. Storefront search min-3-char validation   (was: Encompass; class renamed neutral)
 */
jQuery(document).ready(function ($) {

    /* ------------------------------------------------------------------ */
    /* 1. Product quantity max validation                                  */
    /* ------------------------------------------------------------------ */
    function validateProductQty() {

        var $qtyInput = $('input.qty');
        var $addBtn   = $('.single_add_to_cart_button');

        var maxQty = parseInt($qtyInput.attr('max'), 10);
        var qty    = parseInt($qtyInput.val(), 10);

        $('#qty-error-message').remove();

        if (!isNaN(maxQty) && qty > maxQty) {
            $addBtn.hide();
            $addBtn.after(
                '<div id="qty-error-message" style="color:red;margin-top:10px;">' +
                'You can only purchase up to ' + maxQty + ' item(s).' +
                '</div>'
            );
        } else {
            $addBtn.show();
        }
    }

    $(document).on('keyup input change', 'input.qty', validateProductQty);
    $(document).on('click', '.quantity-plus, .quantity-minus', function () {
        setTimeout(validateProductQty, 50);
    });
    validateProductQty();

    /* ------------------------------------------------------------------ */
    /* 2. Notify-me (back-in-stock) popup                                  */
    /* ------------------------------------------------------------------ */
    $(document).on('click', '.notify-me-btn', function (e) {
        e.preventDefault();

        var productId   = $(this).data('product-id');
        var productName = $(this).data('product-name');

        $('#notify-product-id').val(productId);
        $('.notify-product-name').text(productName);

        $('.notify-heading').show();
        $('.notify-product-name').show();
        $('.notify-instruction').show();

        $('.notify-message').html('');
        $('#notify-email').val('');
        $('#notify-me-form').show();

        $('#notify-me-popup').show();
    });

    $(document).on('click', '.notify-close, .notify-me-overlay', function () {
        $('#notify-me-popup').hide();
    });

    $('#notify-me-form').on('submit', function (e) {
        e.preventDefault();

        var form = $(this);

        $.ajax({
            url: notifyMeAjax.ajax_url,
            type: 'POST',
            data: {
                action: 'apk_notify_me',
                product_id: $('#notify-product-id').val(),
                email: $('#notify-email').val()
            },
            success: function (response) {
                if (response.success) {
                    $('.notify-heading').hide();
                    $('.notify-product-name').hide();
                    $('.notify-instruction').hide();
                    form.hide();
                    $('.notify-message').html(
                        '<div style="color:green;">' + response.data.message + '</div>'
                    );
                } else {
                    $('.notify-message').html(
                        '<div style="color:red;">' + response.data.message + '</div>'
                    );
                }
            },
            error: function () {
                $('.notify-message').html(
                    '<div style="color:red;">Something went wrong.</div>'
                );
            }
        });
    });

    /* ------------------------------------------------------------------ */
    /* 3. Mini-cart hover                                                  */
    /* ------------------------------------------------------------------ */
    var $miniCart = $('.block-myminicart .my-widget_shopping_cart');
    $('.block-myminicart').hover(
        function () { $miniCart.stop(true, true).fadeIn(200); },
        function () { $miniCart.stop(true, true).fadeOut(200); }
    );

    /* ------------------------------------------------------------------ */
    /* 4. Client-side list pagination + search (parts/models widgets)      */
    /* ------------------------------------------------------------------ */
    var itemsPerPage = 4;
    var currentPage  = 1;
    var allItems     = $('.product_list_widget li');
    var filteredItems = allItems;

    function updatePagination() {
        var totalItems = filteredItems.length;
        var totalPages = Math.ceil(totalItems / itemsPerPage);

        if (currentPage > totalPages) currentPage = totalPages || 1;

        // Hide via a class forced by CSS (!important) so no other style keeps an
        // item visible; .hide() alone can be overridden. Always re-scan the DOM.
        $('.product_list_widget li').addClass('shub-hidden');

        var start = (currentPage - 1) * itemsPerPage;
        var end   = Math.min(start + itemsPerPage, totalItems);
        filteredItems.slice(start, end).removeClass('shub-hidden');

        var showingStart = totalItems > 0 ? start + 1 : 0;
        var resultText = totalItems > 0
            ? 'Showing ' + showingStart + '–' + end + ' of ' + totalItems + ' results'
            : 'No results found';
        $('#results-info-custom').text(resultText);

        var pageNumbersHtml = '';
        var maxVisiblePages = 5;
        var startPage = Math.max(1, currentPage - Math.floor(maxVisiblePages / 2));
        var endPage   = Math.min(totalPages, startPage + maxVisiblePages - 1);

        if (endPage - startPage + 1 < maxVisiblePages) {
            startPage = Math.max(1, endPage - maxVisiblePages + 1);
        }

        if (currentPage > 1) {
            pageNumbersHtml += '<li><a class="page-numbers" href="page/' + (currentPage - 1) + '/" data-page="' + (currentPage - 1) + '">Prev</a></li>';
        }
        if (startPage > 1) {
            pageNumbersHtml += '<li><a class="page-numbers" href="page/1/" data-page="1">1</a></li>';
            if (startPage > 2) pageNumbersHtml += '<li><span class="page-numbers dots">…</span></li>';
        }
        for (var i = startPage; i <= endPage; i++) {
            if (i === currentPage) {
                pageNumbersHtml += '<li><span aria-current="page" class="page-numbers current">' + i + '</span></li>';
            } else {
                pageNumbersHtml += '<li><a class="page-numbers" href="page/' + i + '/" data-page="' + i + '">' + i + '</a></li>';
            }
        }
        if (endPage < totalPages) {
            if (endPage < totalPages - 1) pageNumbersHtml += '<li><span class="page-numbers dots">…</span></li>';
            pageNumbersHtml += '<li><a class="page-numbers" href="page/' + totalPages + '/" data-page="' + totalPages + '">' + totalPages + '</a></li>';
        }
        if (currentPage < totalPages) {
            pageNumbersHtml += '<li><a class="page-numbers" href="page/' + (currentPage + 1) + '/" data-page="' + (currentPage + 1) + '">Next</a></li>';
        }

        $('#page-numbers').html(pageNumbersHtml);

        $(document).off('click', '.page-numbers[data-page]').on('click', '.page-numbers[data-page]', function (e) {
            e.preventDefault();
            currentPage = parseInt($(this).data('page'), 10);
            updatePagination();
        });
    }

    var searchTimeout;
    $(document).on('input', '#product-search', function () {
        var $this = $(this);
        clearTimeout(searchTimeout);
        searchTimeout = setTimeout(function () {
            var search = $this.val().trim().toLowerCase();
            filteredItems = allItems.filter(function () {
                var title = $(this).find('.product-title').text().toLowerCase();
                var sku   = ($(this).data('sku') || '').toString().toLowerCase();
                return title.indexOf(search) !== -1 || sku.indexOf(search) !== -1;
            });
            currentPage = 1;
            updatePagination();
        }, 300);
    });

    function reinitializePagination() {
        allItems = $('.product_list_widget li');
        filteredItems = allItems;
        currentPage = 1;
        if (allItems.length > 0) {
            updatePagination();
        } else {
            $('#results-info-custom').text('No results found');
            $('#page-numbers').html('');
        }
    }

    if (allItems.length > 0) {
        updatePagination();
    } else {
        $('#results-info-custom').text('No results found');
        $('#page-numbers').html('');
    }

    $(document).on('partsLoaded', reinitializePagination);
    reinitializePagination();

    /* ------------------------------------------------------------------ */
    /* 5. Header social icon fix (twitter -> x)                            */
    /* ------------------------------------------------------------------ */
    window.addEventListener('load', function () {
        var headerSocial = document.querySelector('.header-social');
        if (headerSocial) {
            headerSocial.querySelectorAll('span.icon.fa.fa-twitter').forEach(function (span) {
                span.classList.remove('fa-twitter');
                span.classList.add('fa-x-twitter');
            });
        }
    });

    /* ------------------------------------------------------------------ */
    /* 6. Storefront search min-3-char validation                          */
    /* (class renamed .encompass-search-* -> .storefront-search-* neutral) */
    /* ------------------------------------------------------------------ */
    $(document).on('submit', '.storefront-search-form', function (e) {
        e.preventDefault();
        e.stopImmediatePropagation();

        var $form  = $(this);
        var $input = $form.find('.storefront-search-input');
        var $error = $form.find('.search-error');
        var value  = $.trim($input.val());

        if (value.length < 3) {
            $error.text('Please enter at least 3 characters.').show();
            $input.addClass('input-error');
            return false;
        }

        this.submit();
    });

    $(document).on('input', '.storefront-search-input', function () {
        var $form  = $(this).closest('form');
        var $error = $form.find('.search-error');

        if ($.trim(this.value).length >= 3) {
            $error.hide();
            $(this).removeClass('input-error');
        }
    });

});
