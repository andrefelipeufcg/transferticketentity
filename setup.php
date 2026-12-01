<?php

use GlpiPlugin\Transferticketentity\Entity as TransferTicketEntityEntity;
use GlpiPlugin\Transferticketentity\Profile as TransferTicketEntityProfile;
use GlpiPlugin\Transferticketentity\Ticket as TransferTicketEntityTicket;

define('PLUGIN_TRANSFERTICKETENTITY_VERSION', '1.5.0');
define('PLUGIN_TRANSFERTICKETENTITY_MIN_GLPI', '11.0.0');
define('PLUGIN_TRANSFERTICKETENTITY_MAX_GLPI', '12.0.99');

function plugin_init_transferticketentity()
{
    global $PLUGIN_HOOKS;

    Plugin::registerClass(TransferTicketEntityProfile::class, ['addtabon' => 'Profile']);
    Plugin::registerClass(TransferTicketEntityTicket::class, ['addtabon' => 'Ticket']);
    Plugin::registerClass(TransferTicketEntityEntity::class, ['addtabon' => 'Entity']);

    $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::TIMELINE_ANSWER_ACTIONS]['transferticketentity'] = [
        TransferTicketEntityTicket::class,
        'getTimelineActions',
    ];

    $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::ITEM_ADD]['transferticketentity']['ProfileRight'] = 'plugin_transferticketentity_profile_right_saved';
    $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::ITEM_UPDATE]['transferticketentity']['ProfileRight'] = 'plugin_transferticketentity_profile_right_saved';
    $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::PRE_ITEM_FORM]['transferticketentity'] = [\GlpiPlugin\Transferticketentity\SolutionGuard::class, 'showWarning'];
    $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::PRE_ITEM_ADD]['transferticketentity']['ITILSolution'] = [\GlpiPlugin\Transferticketentity\SolutionGuard::class, 'checkSolution'];
    $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::PRE_ITEM_UPDATE]['transferticketentity']['Ticket'] = [\GlpiPlugin\Transferticketentity\SolutionGuard::class, 'checkTicket'];
    if (defined(\Glpi\Plugin\Hooks::class . '::POST_PREPAREUPDATE')) {
        $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::POST_PREPAREUPDATE]['transferticketentity']['Ticket'] = [
            \GlpiPlugin\Transferticketentity\Controller\TicketController::class,
            'applyTransferSlaSetting',
        ];
    } else {
        $PLUGIN_HOOKS[\Glpi\Plugin\Hooks::ITEM_UPDATE]['transferticketentity']['Ticket'] = [
            \GlpiPlugin\Transferticketentity\Controller\TicketController::class,
            'applyTransferSettingsAfterUpdate',
        ];
    }

    $PLUGIN_HOOKS['csrf_compliant']['transferticketentity'] = true;
    $PLUGIN_HOOKS['add_css']['transferticketentity'] = 'css/style.css';
    $PLUGIN_HOOKS['config_page']['transferticketentity'] = 'front/config.form.php';
}

function plugin_version_transferticketentity()
{
    return [
        'name'           => 'TransferTicketEntity',
        'version'        => PLUGIN_TRANSFERTICKETENTITY_VERSION,
        'author'         => 'André Felipe Andrade (andrefelipeufcg), Département de Maine-et-Loire, Yannick COMBA',
        'license'        => 'GPLv3+',
        'homepage'       => 'https://github.com/andrefelipeufcg/transferticketentity/',
        'requirements'   => [
            'glpi'   => [
                'min' => PLUGIN_TRANSFERTICKETENTITY_MIN_GLPI,
                'max' => PLUGIN_TRANSFERTICKETENTITY_MAX_GLPI,
            ],
        ],
    ];
}

function plugin_transferticketentity_check_prerequisites()
{
    return true;
}

function plugin_transferticketentity_check_config($verbose = false)
{
    if ($verbose) {
        echo __s('Installed / not configured', 'transferticketentity');
    }
    return true;
}

function plugin_transferticketentity_options()
{
    return [
        Plugin::OPTION_AUTOINSTALL_DISABLED => true,
    ];
}
