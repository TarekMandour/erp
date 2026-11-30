<script>
$(function () {
    var inventorySides = @json($inventorySides);
    var inventoryTreeIds = @json($inventoryTreeIds);
    var $warehouse = $('[name="warehouse_id"]');
    var $counter = $('#counter_account_id');

    function warnIfInventory() {
        $('#counter_inventory_warning').toggleClass('d-none', inventoryTreeIds.indexOf(Number($counter.val())) === -1);
    }

    // حساب مخزون المستودع لا يصلح مقابلاً لنفسه
    function applyWarehouse() {
        var side = inventorySides[$warehouse.val()];
        $('#inventory_account_label').val(side ? side.label : '');
        $counter.find('option').prop('disabled', false);
        if (side) {
            var $same = $counter.find('option[value="' + side.id + '"]').prop('disabled', true);
            if ($same.is(':selected')) {
                $counter.val(null).trigger('change');
            }
        }
        warnIfInventory();
    }

    $warehouse.on('change', applyWarehouse);
    $counter.on('change', warnIfInventory);
    applyWarehouse();
});
</script>
