function dropdownAllowTransferChange() {
    const form = $('#transferticketentity');
    form.off('change')
    const dropdownAllowTransfer = $('select[name=allow_transfer]')
    const dropdownOnlyTransfer = $('select[name=allow_entity_only_transfer]');
    const dropdownDefaultGroup = $('select[name=groups_id]');
    const dropdownKeepSla = $('select[name=keep_sla]');
    const dropdownJustificationTransfer = $('select[name=justification_transfer]');
    const dropdownKeepCategory = $('select[name=keep_category]');
    const dropdownITILCategoriesId = $('select[name=itilcategories_id]');
    const solutionFields = form.find('select[name=allow_category], select[name=allow_group]');
    solutionFields.closest('.form-field').toggle(dropdownAllowTransfer.val() !== '0');
    if (dropdownAllowTransfer.val() === '0') {
        dropdownOnlyTransfer.closest('.form-field').hide();
        dropdownOnlyTransfer.val('0');
        dropdownOnlyTransfer.trigger('change');
        dropdownDefaultGroup.closest('.form-field').hide();
        dropdownDefaultGroup.val('0');
        dropdownDefaultGroup.trigger('change');
        dropdownKeepSla.closest('.form-field').hide();
        dropdownKeepSla.val('0');
        dropdownKeepSla.trigger('change');
        dropdownJustificationTransfer.closest('.form-field').hide();
        dropdownJustificationTransfer.val('0');
        dropdownJustificationTransfer.trigger('change');
        dropdownKeepCategory.closest('.form-field').hide();
        dropdownKeepCategory.val('0');
        dropdownKeepCategory.trigger('change');
        dropdownITILCategoriesId.closest('.form-field').hide();
        dropdownITILCategoriesId.val('0');
        dropdownITILCategoriesId.trigger('change');
    } else {
        dropdownOnlyTransfer.closest('.form-field').show();
        if (dropdownOnlyTransfer.val() === '1') {
            dropdownDefaultGroup.closest('.form-field').show();
        } else {
            dropdownDefaultGroup.closest('.form-field').hide();
            dropdownDefaultGroup.val('0');
            dropdownDefaultGroup.trigger('change');
        }
        dropdownKeepSla.closest('.form-field').show();
        dropdownJustificationTransfer.closest('.form-field').show();
        dropdownKeepCategory.closest('.form-field').show();
        if (dropdownKeepCategory.val() === '0') {
            dropdownITILCategoriesId.closest('.form-field').show();
        } else {
            dropdownITILCategoriesId.closest('.form-field').hide();
            dropdownITILCategoriesId.val('0');
            dropdownITILCategoriesId.trigger('change');
        }
    }
    form.off('submit').on('submit', function(event) {
        if (
            dropdownAllowTransfer.val() === '1'
            && dropdownOnlyTransfer.val() === '1'
            && !(parseInt(dropdownDefaultGroup.val(), 10) > 0)
        ) {
            event.preventDefault();
            glpi_toast_error(__('Select a valid assigned group when group assignment is required.', 'transferticketentity'));
        }
    });
    form.on('change', function(event) {
        dropdownAllowTransferChange();
    })
}

$(function() {
    dropdownAllowTransferChange();
})
