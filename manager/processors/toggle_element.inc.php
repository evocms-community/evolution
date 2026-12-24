<?php
/**
 * Enable/disable an element from the lists of the manager (ajax).
 *
 * Included by the save_*.processor.php files, which check the save_* permission first and set
 * $toggle = array(
 *     'table'       => table name without prefix,
 *     'lockType'    => element type used by elementIsLocked(),
 *     'beforeEvent' => event invoked before saving,
 *     'afterEvent'  => event invoked after saving
 * )
 */
if (!defined('IN_MANAGER_MODE') || IN_MANAGER_MODE !== true) {
    die('<b>INCLUDE_ORDERING_ERROR</b><br /><br />Please use the EVO Content Manager instead of accessing this file directly.');
}

$toggleTable = $modx->getFullTableName($toggle['table']);
$toggleId = isset($_POST['id']) ? (int)$_POST['id'] : 0;
$toggleDisabled = $_POST['toggle_disabled'] == '1' ? 1 : 0;
$toggleError = '';

$toggleLabel = $_lang['lock_element_type_' . $toggle['lockType']];
$toggleRow = $modx->db->getRow($modx->db->select('name, locked', $toggleTable, "id='{$toggleId}'"));

if (!$toggleRow) {
    $toggleError = $_lang['error_no_id'];
} elseif ($toggleRow['locked'] == 1 && $_SESSION['mgrRole'] != 1) {
    // same rule as the edit forms: locked elements are for administrators only
    $toggleError = $_lang['error_no_privileges'];
} elseif ($toggleLock = $modx->elementIsLocked($toggle['lockType'], $toggleId)) {
    $toggleError = sprintf($_lang['lock_msg'], $toggleLock['username'], $toggleLabel);
} elseif ($toggle['table'] === 'site_plugins' && !$toggleDisabled) {
    // disallow duplicate names for active plugins
    $toggleName = $modx->db->escape($toggleRow['name']);
    $rs = $modx->db->select('COUNT(*)', $toggleTable, "name='{$toggleName}' AND id!='{$toggleId}' AND disabled='0'");
    if ($modx->db->getValue($rs) > 0) {
        $toggleError = sprintf($_lang['duplicate_name_found_general'], $toggleLabel, $toggleRow['name']);
    }
}

if ($toggleError === '') {
    $modx->invokeEvent($toggle['beforeEvent'], array(
        'mode' => 'upd',
        'id' => $toggleId
    ));

    $modx->db->update(array(
        'disabled' => $toggleDisabled,
        'editedon' => time() + $modx->config['server_offset_time']
    ), $toggleTable, "id='{$toggleId}'");

    $modx->invokeEvent($toggle['afterEvent'], array(
        'mode' => 'upd',
        'id' => $toggleId
    ));

    // Set the item name for logger
    $_SESSION['itemname'] = $toggleRow['name'];

    // empty cache
    $modx->clearCache('full');
}

header('Content-Type: application/json; charset=utf-8');
echo json_encode(array(
    'success' => $toggleError === '',
    'disabled' => $toggleDisabled,
    'message' => iconv($modx->config['modx_charset'], 'utf-8', $toggleError)
));
