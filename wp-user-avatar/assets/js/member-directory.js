(function ($) {

    $(function () {

        $('.ppressmd-member-directory-sorting-a-text').on('click', function (e) {

            e.preventDefault();

            $(this).trigger('blur').next().toggle()
        });

        // close dropdown menu when outside is clicked.
        $(document).on('click', function (e) {
            if ($(e.target).prop('class') !== 'ppressmd-member-directory-sorting-a-text') {
                $('.ppressmd-member-directory-sorting-a .ppressmd-new-dropdown').hide();
            }
        });

        var filterStateVar = null;

        $('.ppressmd-member-directory-filters-a').on('click', function (e) {

            var _this = $(this), parent = _this.parents('.ppressmd-member-directory-header');

            filterStateVar = filterStateVar === null ? parent.hasClass('ppmd-filters-expand') : filterStateVar;

            e.preventDefault();

            filterStateVar = !filterStateVar;

            $('a', _this).trigger('blur');

            if (filterStateVar) {
                $('.ppressmd-member-directory-filters-bar', parent).removeClass('.ppressmd-header-row-invisible')
                    .find('.ppressmd-search').css('display', 'grid');
                $('.ppress-material-icons.ppress-down', _this).hide();
                $('.ppress-material-icons.ppress-up', _this).css('display', 'inline');

            } else {
                $('.ppressmd-member-directory-filters-bar', parent).addClass('.ppressmd-header-row-invisible')
                    .find('.ppressmd-search').css('display', 'none');
                $('.ppress-material-icons.ppress-down', _this).css('display', 'inline');
                $('.ppress-material-icons.ppress-up', _this).hide();
            }
        });

        // Only initialise the filter fields the member directory itself renders, and never let Select2
        // read options from data-* attributes (it would pass e.g. data-dropdown-parent straight to $(),
        // which parses HTML). Our markup only sets data-placeholder and data-allow-clear.
        $('.pp-member-directory select.ppmd-select2').each(function () {
            var $el = $(this),
                options = {
                    placeholder: String($el.attr('data-placeholder') || ''),
                    allowClear: $el.attr('data-allow-clear') === 'true',
                    dropdownParent: $(document.body)
                };

            $.each($.map(this.attributes, function (attr) {
                return attr.name.indexOf('data-') === 0 ? attr.name : null;
            }), function (i, name) {
                $el.removeAttr(name);
            });

            $el.removeData().select2(options);
        });

        $('.pp-member-directory input.ppmd-date').each(function () {
            $(this).flatpickr($(this).data('config'));
        })
    });

    $(window).on('load', function () {

        var $grid = $('.ppmd-members-wrap').imagesLoaded(function () {
            $grid.masonry({
                itemSelector: '.ppmd-member-wrap',
                columnWidth: '.ppmd-member-wrap',
                gutter: '.ppmd-member-gutter',
                percentPosition: true
            });
        });
    });

})(jQuery);