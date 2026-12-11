$(function() {
    const root = $('#tte-settings');
    if (root.length === 0) {
        return;
    }

    const ajaxUrl = root.data('ajax-url');
    const text = (key) => root.attr('data-text-' + key) || '';
    const overlay = $('#tte-settings-overlay');
    const overlayText = $('#tte-settings-overlay-text');
    const checkboxNames = {
        entities: 'entities_id[]',
        profiles: 'profiles_id[]',
        groups: 'groups_id[]',
    };
    const activeOverlays = new Map();
    let overlayId = 0;

    // Bootstrap appends tooltip popups to body, so also remove any detached popup.
    function hideOpenTooltips() {
        document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach(function(trigger) {
            const tooltip = bootstrap.Tooltip.getInstance(trigger);
            if (tooltip) {
                tooltip.hide();
            }
        });
        document.querySelectorAll('.tooltip.show').forEach(function(popup) {
            popup.classList.remove('show');
            popup.remove();
        });
    }

    document.addEventListener('pointerout', function(event) {
        const trigger = $(event.target).closest('[data-bs-toggle="tooltip"]')[0];
        if (trigger && !trigger.contains(event.relatedTarget)) {
            hideOpenTooltips();
        }
    }, true);

    // Hide helpers when navigating between settings tabs or leaving the page.
    $(document).on('click', '[data-bs-toggle="tab"], [data-bs-toggle="pill"]', hideOpenTooltips);
    $(document).on('mouseleave', '[data-bs-toggle="tooltip"]', hideOpenTooltips);

    function showOverlay(message) {
        const id = ++overlayId;
        activeOverlays.set(id, message);
        overlayText.text(message);
        overlay.css('display', 'flex');
        return id;
    }

    function hideOverlay(id) {
        activeOverlays.delete(id);
        const messages = Array.from(activeOverlays.values());
        if (messages.length === 0) {
            overlay.hide();
        } else {
            overlayText.text(messages[messages.length - 1]);
        }
    }

    function showError(message) {
        if (typeof glpi_toast_error === 'function') {
            glpi_toast_error(_.escape(message));
        } else {
            window.alert(message);
        }
    }

    function responseMessage(xhr, fallback) {
        const body = xhr.responseJSON;
        if (body && typeof body.message === 'string' && body.message !== '') {
            return body.message;
        }
        return fallback;
    }

    function checkboxes(form, kind) {
        return form.find('input[type="checkbox"][name="' + checkboxNames[kind] + '"]');
    }

    function syncGroupEntityCheckbox(entity) {
        const groups = checkboxes(entity, 'groups');
        entity.find('[data-select-entity-groups]').prop(
            'checked',
            groups.length > 0 && groups.filter(':checked').length === groups.length
        );
    }

    function normalizeFilterText(value) {
        return value.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase();
    }

    function setGroupExpanded(entity, expanded) {
        entity.find('[data-group-toggle]').attr('aria-expanded', String(expanded));
        entity.find('[data-group-children]').prop('hidden', !expanded);
    }

    $(document).on('click', 'form[data-form="groups"] [data-group-toggle]', function() {
        const entity = $(this).closest('[data-group-entity]');
        setGroupExpanded(entity, $(this).attr('aria-expanded') !== 'true');
    });

    $(document).on('input', '.tte-settings-form [data-list-filter]', function() {
        const form = $(this).closest('form');
        const terms = normalizeFilterText(this.value.trim()).split(/\s+/).filter(Boolean);
        const matches = (value) => {
            const text = normalizeFilterText(value);
            return terms.every((term) => text.includes(term));
        };

        if (form.attr('data-form') === 'groups') {
            const filtering = terms.length > 0;
            const wasFiltering = form.data('tteFiltering') === true;
            form.find('[data-group-entity]').each(function() {
                const entity = $(this);
                const entityName = entity.find('[data-group-entity-label]').text();
                if (filtering && !wasFiltering) {
                    entity.data('tteExpandedBeforeFilter', entity.find('[data-group-toggle]').attr('aria-expanded') === 'true');
                }
                let hasMatches = false;
                entity.find('[data-filter-item]').each(function() {
                    const item = $(this);
                    const visible = matches(entityName + ' ' + item.text());
                    item.toggleClass('d-none', !visible);
                    hasMatches = hasMatches || visible;
                });
                entity.toggleClass('d-none', !hasMatches);
                if (filtering && hasMatches) {
                    setGroupExpanded(entity, true);
                } else if (!filtering && wasFiltering) {
                    setGroupExpanded(entity, entity.data('tteExpandedBeforeFilter') === true);
                    entity.removeData('tteExpandedBeforeFilter');
                }
            });
            form.data('tteFiltering', filtering);
        } else {
            form.find('.tte-settings-select-list [data-filter-item]').each(function() {
                const item = $(this);
                item.toggleClass('d-none', !matches(item.text()));
            });
        }
    });

    // The native GLPI tab loader requests these URLs: show the loading overlay while they run.
    function isSettingsTabRequest(settings) {
        const url = decodeURIComponent(String(settings.url || ''));
        return url.indexOf('common.tabs.php') !== -1 && url.indexOf('Transferticketentity') !== -1;
    }

    function initEntityForms() {
        $('form[data-form="entities"]').each(function() {
            const form = $(this);
            if (form.data('tteInitialized')) {
                return;
            }
            form.data('tteInitialized', true);
            refreshEntityForm(form);
        });
    }

    function isTransferAllowed(form) {
        return String(form.find('select[name="allow_transfer"]').val()) === '1';
    }

    // Shows only the fields that apply to the current choices and resets the hidden ones.
    function refreshEntityForm(form) {
        const field = (name) => form.find('select[name="' + name + '"]');
        const hide = (name, hidden) => {
            const select = field(name);
            select.closest('.form-field').toggle(!hidden);
            if (hidden && String(select.val()) !== '0') {
                select.val('0').trigger('change');
            }
        };

        const allowed = isTransferAllowed(form);
        hide('allow_entity_only_transfer', !allowed);
        hide('keep_sla', !allowed);
        hide('justification_transfer', !allowed);
        hide('keep_category', !allowed);
        hide('groups_id', !allowed || String(field('allow_entity_only_transfer').val()) !== '1');
        hide('itilcategories_id', !allowed || String(field('keep_category').val()) === '1');
        field('allow_category').closest('.form-field').toggle(allowed);
        field('allow_group').closest('.form-field').toggle(allowed);
    }

    $(document).on('ajaxSend', function(event, xhr, settings) {
        if (isSettingsTabRequest(settings)) {
            settings.tteOverlayId = showOverlay(text('loading'));
        }
    });

    $(document).on('ajaxComplete', function(event, xhr, settings) {
        if (settings.tteOverlayId) {
            hideOverlay(settings.tteOverlayId);
            setTimeout(initEntityForms, 0);
        }
    });

    $(document).on('glpi.tab.loaded', initEntityForms);

    // Tabs already loaded keep their old HTML: reload them so every view shows the data that was just saved.
    function refreshOtherPanes(form) {
        const ownPane = form.closest('[data-glpi-tab-content]');
        $('a[data-glpi-ajax-content]').each(function() {
            const link = $(this);
            const pane = $(link.attr('data-bs-target'));
            if (pane.length === 0 || pane.is(ownPane) || pane.html().trim() === '') {
                return;
            }
            $.get(link.attr('data-glpi-ajax-content'), function(html) {
                pane.html(html);
            });
        });
    }

    $(document).on('click', '[data-select-all], [data-clear-all]', function() {
        const button = $(this);
        const checked = button.is('[data-select-all]');
        const kind = button.attr(checked ? 'data-select-all' : 'data-clear-all');
        const form = button.closest('form');
        checkboxes(form, kind).prop('checked', checked);
        if (kind === 'groups') {
            form.find('[data-group-entity]').each(function() {
                syncGroupEntityCheckbox($(this));
            });
        }
    });

    $(document).on('change', 'form[data-form="groups"] [data-select-entity-groups]', function() {
        checkboxes($(this).closest('[data-group-entity]'), 'groups').prop('checked', this.checked);
    });

    $(document).on('change', 'form[data-form="groups"] input[name="groups_id[]"]', function() {
        syncGroupEntityCheckbox($(this).closest('[data-group-entity]'));
    });

    $(document).on('change', 'form[data-form="entities"] select[name="allow_transfer"]', function() {
        refreshEntityForm($(this).closest('form'));
    });

    $(document).on('change', 'form[data-form="entities"] select[name="allow_entity_only_transfer"]', function() {
        const form = $(this).closest('form');
        refreshEntityForm(form);
        if ($(this).val() !== '1') {
            return;
        }
        const groupSelect = form.find('select[name="groups_id"]');
        const defaultGroup = parseInt(form.attr('data-default-group-id'), 10) || 0;
        if (String(groupSelect.val() || '0') === '0' && groupSelect.find('option[value="' + defaultGroup + '"]').length) {
            groupSelect.val(String(defaultGroup)).trigger('change');
        }
    });

    $(document).on('change', 'form[data-form="entities"] select[name="keep_category"]', function() {
        refreshEntityForm($(this).closest('form'));
    });

    $(document).on('submit', 'form.tte-settings-form', function(event) {
        event.preventDefault();
        const form = $(this);
        const kind = form.attr('data-form');
        const messages = {entities: text('select-entity'), profiles: text('select-profile'), groups: text('select-group')};
        if (kind in checkboxNames && checkboxes(form, kind).filter(':checked').length === 0) {
            showError(messages[kind]);
            return;
        }

        const overlayId = showOverlay(text('saving'));
        $.ajax({
            url: ajaxUrl,
            method: 'POST',
            dataType: 'json',
            data: form.serialize(),
        }).done(function(response) {
            if (typeof glpi_toast_success === 'function') {
                glpi_toast_success(response.message);
            }
            refreshOtherPanes(form);
            if (kind === 'entities' && typeof response.assigned_group_id !== 'undefined') {
                form.attr('data-default-group-id', response.assigned_group_id);
                // Keep the read-only field of the Groups tab in sync when it is displayed on the same page.
                $('select[name="assigned_group_id_display"]').val(String(response.assigned_group_id)).trigger('change');
            }
        }).fail(function(xhr) {
            showError(responseMessage(xhr, text('save-error')));
        }).always(function() {
            hideOverlay(overlayId);
        });
    });
});
