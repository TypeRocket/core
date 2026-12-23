const $ = window.jQuery;

export function date_picker(obj) {
    if ($.isFunction($.fn.datepicker)) {
        $(obj).find('.tr-date-picker[name]').each(function() {
            if ($.data(this, 'datepicker') || this.closest('.tr-repeater-group-template')) return;
            let date_format = $(this).data('format');
            let date_format_picker = 'dd/mm/yy';
            if (date_format) { date_format_picker = date_format; }
            $(this)
                .removeClass('hasDatepicker')
                .datepicker({
                    beforeShow: function(input, inst) {
                        $('#ui-datepicker-div').addClass('tr-datepicker-container');
                    },
                    dateFormat: date_format_picker
                });
        });
    }
}