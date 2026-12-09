<?php
use Illuminate\Support\Facades\Http;

if (!defined('MODX_BASE_PATH')) {
    die('What are you doing? Get out of here!');
}

if (empty($_SESSION['mgrInternalKey'])) {
    return;
}
// get manager role
$role = isset($_SESSION['mgrRole']) ? $_SESSION['mgrRole'] : '';
$user = isset($_SESSION['mgrShortname']) ? $_SESSION['mgrShortname'] : '';
$wdgVisibility = isset($wdgVisibility) ? $wdgVisibility : '';
$ThisRole = isset($ThisRole) ? $ThisRole : '';
$ThisUser = isset($ThisUser) ? $ThisUser : '';
$showButton = isset($showButton) ? $showButton : 'AdminOnly';
$result = '';

if ($role != 1 && $wdgVisibility == 'AdminOnly') {

} else if ($role == 1 && $wdgVisibility == 'AdminExcluded') {

} else if ($role != $ThisRole && $wdgVisibility == 'ThisRoleOnly') {

} else if ($user != $ThisUser && $wdgVisibility == 'ThisUserOnly') {

} else {

    //lang
    $_lang = array();
    $plugin_path = MODX_BASE_PATH . "assets/plugins/updater/";
    include($plugin_path . 'lang/en.php');
    if (file_exists($plugin_path . 'lang/' . evo()->getLocale() . '.php')) {
        include($plugin_path . 'lang/' . evo()->getLocale() . '.php');
    }

    $e = evo()->event;
    if ($e->name == 'OnSiteRefresh') {
        cache()->store('updater')->flush();
    }

    if ($e->name == 'OnManagerWelcomeHome') {
        $output = '';

        $currentVersion = evo()->getVersionData()['version'];
        $_currentVersion = explode('.', $currentVersion);

        $info = cache()->store('updater')->remember('updatedata', 3600, function() {
            $updateRepository = evo()->getConfig('UpgradeRepository', 'evocms-community/evolution');
            try {
            	$response = Http::get('https://api.github.com/repos/' . $updateRepository . '/releases');
			} catch (\Exception $e) {
				return [];
			}
            if (!$response->successful() || empty($response->json())) {

                return [];
            }
            return $response->json();
        });
        if(empty($info)) return;
        $updateData = [];
        foreach ($info as $item) {
            $version = $item['tag_name'] ?? '';
            if (!preg_match('/^[0-9]+\.[0-9]+\.[0-9]+$/D', $version) || !empty($item['draft']) || !empty($item['prerelease'])
                || explode('.', $version)[0] !== $_currentVersion[0] || version_compare($version, $currentVersion, '<=')
                || ($updateData && version_compare($version, $updateData['version'], '<='))) {
                continue;
            }
            $assets = array_column($item['assets'] ?? [], 'browser_download_url', 'name');
            $updateData = ['version' => $version, 'url' => $assets['web-install.zip'] ?? '', 'sums' => $assets['SHA256SUMS'] ?? ''];
        }

        if ($updateData) {
            $updateButton = '';
            if (($role == 1 || $showButton !== 'AdminOnly') && $showButton !== 'hide') {
                if (file_exists(MODX_BASE_PATH . 'core/custom/composer.json')) {
                    $updateButton = $_lang['web_custom_build'];
                } elseif (!$updateData['url'] || !$updateData['sums']) {
                    $updateButton = $_lang['web_package_missing'];
                } else {
                    $url = htmlspecialchars($updateData['url'], ENT_QUOTES, 'UTF-8');
                    $sums = htmlspecialchars($updateData['sums'], ENT_QUOTES, 'UTF-8');
                    $guide = MODX_SITE_URL . 'assets/plugins/updater/web-update.' . (evo()->getLocale() === 'ru' ? 'ru' : 'en') . '.html';
                    $updateButton = '<p><a class="btn btn-sm btn-primary" href="' . $url . '">' . $_lang['web_package'] . '</a> '
                        . '<a href="' . $sums . '">SHA-256</a></p><a href="' . $guide . '">' . $_lang['web_update_guide'] . '</a>';
                }
            }
            $output = '<div class="card-body">' . $_lang['cms_outdated_msg'] . ' <strong>' . $updateData['version'] . '</strong> <br><br>
                ' . $updateButton . '
                <small style="color:red;font-size:10px"> ' . $_lang['bkp_before_msg'] . '</small></div>';

            $widgets['updater'] = array(
                'menuindex' => '1',
                'id' => 'updater',
                'cols' => 'col-sm-12',
                'icon' => 'fa-exclamation-triangle',
                'title' => $_lang['system_update'],
                'body' => $output
            );

            $e->output(serialize($widgets));
        }
    }

}
