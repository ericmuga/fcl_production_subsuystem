(function ($) {
    $(document).on('shown.bs.collapse', '.mrp-capture .collapse', function () {
        if (!$.fn.DataTable) return;
        $(this).find('table.dataTable').each(function () {
            if (!$.fn.DataTable.isDataTable(this)) return;
            const table = $(this).DataTable();
            table.columns.adjust();
            if (table.responsive) table.responsive.recalc();
        });
    });
})(jQuery);
