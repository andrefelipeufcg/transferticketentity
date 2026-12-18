$(function () {
    const panel = $('form .tte-settings-form[data-form="profiles"]');
    const use = panel.find('select[name^="_plugin_transferticketentity_use["]');
    const bypass = panel.find('select[name^="_plugin_transferticketentity_bypass["]');

    use.off('change.transferticketentity').on('change.transferticketentity', function () {
        if (this.value === '0' && bypass.val() === '1') {
            bypass.val('0').trigger('change');
        }
    });
    bypass.off('change.transferticketentity').on('change.transferticketentity', function () {
        if (this.value === '1' && use.val() === '0') {
            use.val('1').trigger('change');
        }
    });
});
