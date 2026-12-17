<?php

/** This file is part of KCFinder project
  *
  *      @desc Browser calling script
  *   @package KCFinder
  *   @version 2.54
  *    @author Pavel Tzonkov <sunhater@sunhater.com>
  * @copyright 2010-2014 KCFinder Project
  *   @license http://www.opensource.org/licenses/gpl-2.0.php GPLv2
  *   @license http://www.opensource.org/licenses/lgpl-2.1.php LGPLv2
  *      @link http://kcfinder.sunhater.com
  */

require "core/autoload.php"; // Init MODX

function returnNoPermissionsMessage($role) {
	global $_lang;
	echo sprintf($_lang['files_management_no_permission'], $role);
	exit;
}

try {
    $browser = new browser($modx);
    $browser->action();
} catch (\EvolutionCMS\Services\ManagerFiles\FileException $error) {
    http_response_code($error->status);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'error' => $error->getMessage(), 'message' => $error->getMessage()]);
} catch (\Throwable $error) {
    error_log('MCPUK file API: ' . $error->getMessage());
    http_response_code(503);
    header('Content-Type: application/json; charset=UTF-8');
    echo json_encode(['success' => false, 'error' => 'Файловая операция не завершена.', 'message' => 'Файловая операция не завершена.']);
}
