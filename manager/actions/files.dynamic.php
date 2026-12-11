<?php
if( ! defined('IN_MANAGER_MODE') || IN_MANAGER_MODE !== true) {
    die("<b>INCLUDE_ORDERING_ERROR</b><br /><br />Please use the EVO Content Manager instead of accessing this file directly.");
}
if (!$modx->hasPermission('file_manager')) {
    $modx->webAlertAndQuit($_lang["error_no_privileges"]);
}
$token_check = checkToken();
$newToken = makeToken();

// settings
$theme_image_path = MODX_MANAGER_URL . 'media/style/' . $modx->getConfig('manager_theme') . '/images/';
$excludes = array(
    '.',
    '..',
    '.svn',
    '.git',
    '.idea'
);
$alias_suffix = (!empty($friendly_url_suffix)) ? ',' . ltrim($friendly_url_suffix, '.') : '';
$editablefiles = explode(',', 'txt,php,tpl,less,sass,scss,shtml,html,htm,xml,js,css,pageCache,htaccess,json,ini' . $alias_suffix);
$inlineviewablefiles = explode(',', 'txt,php,tpl,less,sass,scss,html,htm,xml,js,css,pageCache,htaccess,json,ini' . $alias_suffix);
$viewablefiles = explode(',', 'jpg,gif,png,ico');

$editablefiles = add_dot($editablefiles);
$inlineviewablefiles = add_dot($inlineviewablefiles);
$viewablefiles = add_dot($viewablefiles);

$protected_path = array();
/* jp only
if($_SESSION['mgrRole']!=1)
{
*/
$protected_path[] = MODX_MANAGER_PATH;
$protected_path[] = MODX_BASE_PATH . 'temp/backup';
$protected_path[] = MODX_BASE_PATH . 'assets/backup';

if (!$modx->hasPermission('save_plugin')) {
    $protected_path[] = MODX_BASE_PATH . 'assets/plugins';
}
if (!$modx->hasPermission('save_snippet')) {
    $protected_path[] = MODX_BASE_PATH . 'assets/snippets';
}
if (!$modx->hasPermission('save_template')) {
    $protected_path[] = MODX_BASE_PATH . 'assets/templates';
}
if (!$modx->hasPermission('save_module')) {
    $protected_path[] = MODX_BASE_PATH . 'assets/modules';
}
if (!$modx->hasPermission('empty_cache')) {
    $protected_path[] = MODX_BASE_PATH . 'assets/cache';
}
if (!$modx->hasPermission('import_static')) {
    $protected_path[] = MODX_BASE_PATH . 'temp/import';
    $protected_path[] = MODX_BASE_PATH . 'assets/import';
}
if (!$modx->hasPermission('export_static')) {
    $protected_path[] = MODX_BASE_PATH . 'temp/export';
    $protected_path[] = MODX_BASE_PATH . 'assets/export';
}
/*
}
*/

// Mod added by Raymond
$enablefileunzip = true;
$enablefiledownload = true;
$newfolderaccessmode = octdec(evolutionCMS()->getConfig('new_folder_permissions', '0777'));
$new_file_permissions = octdec(evolutionCMS()->getConfig('new_file_permissions', '0666'));
// End Mod -  by Raymond
// make arrays from the file upload settings
$upload_files = explode(',', evolutionCMS()->getConfig('upload_files', ''));
$upload_images = explode(',', evolutionCMS()->getConfig('upload_images', ''));
$upload_media = explode(',', evolutionCMS()->getConfig('upload_media', ''));
// now merge them
$uploadablefiles = array_merge($upload_files, $upload_images, $upload_media);
$uploadablefiles = add_dot($uploadablefiles);
$filemanager_path = evolutionCMS()->getConfig('filemanager_path', MODX_BASE_PATH);

// end settings

// get the current work directory
if (isset($_REQUEST['path']) && !empty($_REQUEST['path'])) {
    $_REQUEST['path'] = (string) $_REQUEST['path'];
    $startpath = is_dir($_REQUEST['path']) ? $_REQUEST['path'] : removeLastPath($_REQUEST['path']);
} else {
    $startpath = $filemanager_path;
}
$startpath = rtrim($startpath, '/');

$filesApi = \EvolutionCMS\Services\ManagerFiles::manager($modx);
try {
    $filesApi->path($filesApi->relative($startpath));
    if (isset($_REQUEST['path'])) $filesApi->path($filesApi->relative($_REQUEST['path']));
    if ($_SERVER['REQUEST_METHOD'] !== 'POST' && !in_array($_REQUEST['mode'] ?? '', ['', 'drill', 'edit', 'view'], true)) {
        throw new \EvolutionCMS\Services\ManagerFiles\FileException('METHOD_NOT_ALLOWED', 'Для изменения файлов требуется POST.', 405);
    }
} catch (\EvolutionCMS\Services\ManagerFiles\FileException $error) {
    $modx->webAlertAndQuit($error->getMessage());
}

if (!is_readable($startpath)) {
    $modx->webAlertAndQuit($_lang["not_readable_dir"]);
}

// Raymond: get web start path for showing pictures
$rf = realpath($filemanager_path);
$rw = realpath('../');
$webstart_path = str_replace('\\', '/', str_replace($rw, '', $rf));
if (substr($webstart_path, 0, 1) == '/') {
    $webstart_path = '..' . $webstart_path;
} else {
    $webstart_path = '../' . $webstart_path;
}

?>
    <script type="text/javascript">

        var current_path = <?= json_encode($startpath, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;
        function fileApiAction(mode, values) {
            var form = document.createElement('form');
            form.method = 'post'; form.action = 'index.php';
            var data = Object.assign({a: 31, mode: mode, _token: <?= json_encode(csrf_token()) ?>}, values);
            Object.keys(data).forEach(function (key) {
                var input = document.createElement('input'); input.type = 'hidden'; input.name = key; input.value = data[key]; form.appendChild(input);
            });
            document.body.appendChild(form); form.submit();
        }

        function viewfile (url)
        {
            var el = document.getElementById('imageviewer');
            el.innerHTML = '<img src="' + url + '" />';
            el.style.display = 'block'
        }

        function setColor (o, state)
        {
            if (!o){return;
}
            if (state && o.style){o.style.backgroundColor = '#eeeeee';
}else if (o.style){o.style.backgroundColor = 'transparent';
}
        }

        function confirmDelete ()
        {
            return confirm("<?= $_lang['confirm_delete_file'] ?>");
        }

        function confirmDeleteFolder (status)
        {
            if (status !== 'file_exists')return confirm("<?= $_lang['confirm_delete_dir'] ?>");else return confirm("<?= $_lang['confirm_delete_dir_recursive'] ?>");
        }

        function confirmUnzip ()
        {
            return confirm("<?= $_lang['confirm_unzip_file'] ?>");
        }

        function unzipFile (file)
        {
            if (confirmUnzip()) {
                fileApiAction('unzip', {path: current_path, file: decodeURIComponent(file)});
                return false;
            }
        }

        function getFolderName (a)
        {
            var f = window.prompt("<?= $_lang['files_dynamic_new_file_name'] ?>", '');
            if (f) fileApiAction('newfolder', {path: current_path, name: f});
            return false;
        }

        function getFileName (a)
        {
            var f = window.prompt("<?= $_lang['files_dynamic_new_file_name'] ?>", '');
            if (f) fileApiAction('newfile', {path: current_path, name: f});
            return false;
        }

        function deleteFolder (folder, status)
        {
            if (confirmDeleteFolder(status)) {
                fileApiAction('deletefolder', {path: current_path, folderpath: current_path + '/' + decodeURIComponent(folder)});
                return false;
            }
        }

        function deleteFile (file)
        {
            if (confirmDelete()) {
                fileApiAction('delete', {path: current_path + '/' + decodeURIComponent(file)});
                return false;
            }
        }

        function duplicateFile (file)
        {
            var newFilename = prompt("<?= $_lang["files_dynamic_new_file_name"] ?>", file);
            if (newFilename !== null && newFilename !== file) {
                fileApiAction('duplicate', {path: current_path + '/' + decodeURIComponent(file), newFilename: newFilename});
            }
        }

        function renameFolder (dir)
        {
            var newDirname = prompt("<?= $_lang["files_dynamic_new_folder_name"] ?>", dir);
            if (newDirname !== null && newDirname !== dir) {
                fileApiAction('renameFolder', {path: current_path, dirname: decodeURIComponent(dir), newDirname: newDirname});
            }
        }

        function renameFile (file)
        {
            var newFilename = prompt("<?= $_lang["files_dynamic_new_file_name"] ?>", file);
            if (newFilename !== null && newFilename !== file) {
                fileApiAction('renameFile', {path: current_path + '/' + decodeURIComponent(file), newFilename: newFilename});
            }
        }

    </script>

    <h1>
        <i class="<?= $_style['icon_folder_open'] ?>"></i><?= $_lang['manage_files'] ?>
    </h1>

    <div id="actions">
        <div class="btn-group">
            <?php if (get_by_key($_POST, 'mode') == 'save' || get_by_key($_GET, 'mode') == 'edit') : ?>
                <a class="btn btn-success" href="javascript:;" onclick="documentDirty=false;document.editFile.submit();">
                    <i class="<?= $_style["icon_save"] ?>"></i><span><?= $_lang['save'] ?></span>
                </a>
            <?php endif ?>
            <?php
            if (isset($_GET['mode']) && $_GET['mode'] !== 'drill') {
                $href = 'a=31&path=' . urlencode($_REQUEST['path']);
            } else {
                $href = 'a=2';
            }
            if (is_writable($startpath)) {
                $ph = array();
                $ph['style_path'] = $theme_image_path;
                $tpl = '<a class="btn btn-secondary" href="[+href+]" onclick="return getFolderName(this);"><i class="[+image+]"></i><span>[+subject+]</span></a>';
                $ph['image'] = $_style['icon_folder_open'];
                $ph['subject'] = $_lang['add_folder'];
                $ph['href'] = 'index.php?a=31&mode=newfolder&path=' . urlencode($startpath) . '&name=';
                $_ = parsePlaceholder($tpl, $ph);

                $tpl = '<a class="btn btn-secondary" href="[+href+]" onclick="return getFileName(this);"><i class="[+image+]"></i><span>' . $_lang['files.dynamic.php1'] . '</span></a>';
                $ph['image'] = $_style['icon_document'];
                $ph['href'] = 'index.php?a=31&mode=newfile&path=' . urlencode($startpath) . '&name=';
                $_ .= parsePlaceholder($tpl, $ph);
                echo $_;
            }
            ?>
            <a id="Button5" class="btn btn-secondary" href="javascript:;" onclick="documentDirty=false;document.location.href='index.php?<?= $href ?>';">
                <i class="<?= $_style["icon_cancel"] ?>"></i><span><?= $_lang['cancel'] ?></span>
            </a>
        </div>
    </div>

    <div id="ManageFiles">
        <div class="container breadcrumbs">
            <?php
            try {
                if (!empty($_FILES['userfile'])) {
                    $information = fileupload();
                } elseif (get_by_key($_POST, 'mode') == 'save') {
                    echo textsave();
                } elseif (get_by_key($_REQUEST, 'mode') == 'delete') {
                    echo delete_file();
                }
            } catch (\EvolutionCMS\Services\ManagerFiles\FileException $error) {
                echo '<p class="warning">' . htmlspecialchars($error->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
                $_REQUEST['mode'] = 'drill';
            } catch (\League\Flysystem\FilesystemException $error) {
                error_log('Manager file operation: ' . $error->getMessage());
                echo '<p class="warning">Файловая операция не завершена.</p>';
                $_REQUEST['mode'] = 'drill';
            }

            if (in_array($startpath, $protected_path)) {
                $modx->webAlertAndQuit($_lang["files.dynamic.php2"]);
            }

            $tpl = '<i class="[+image+] FilesTopFolder"></i>[+subject+]';
            $ph = array();
            $ph['style_path'] = $theme_image_path;
            // To Top Level with folder icon to the left
            if ($startpath == $filemanager_path || $startpath . '/' == $filemanager_path) {
                $ph['image'] = '' . $_style['icon_folder_open'] . '';
                $ph['subject'] = '<span>Top</span>';
            } else {
                $ph['image'] = '' . $_style['icon_folder_open'] . '';
                $ph['subject'] = '<a href="index.php?a=31&mode=drill&path=' . $filemanager_path . '">Top</a>/';
            }

            echo parsePlaceholder($tpl, $ph);

            $len = strlen($filemanager_path);
            if (substr($startpath, $len, strlen($startpath)) == '') {
                $topic_path = '/';
            } else {
                $topic_path = substr($startpath, $len, strlen($startpath));
                $pieces = explode('/', rtrim($topic_path, '/'));
                $path = '';
                $count = count($pieces);
                foreach ($pieces as $i => $v) {
                    if (empty($v)) {
                        continue;
                    }
                    $path .= rtrim($v, '/') . '/';
                    if (1 < $count) {
                        $href = 'index.php?a=31&mode=drill&path=' . urlencode($filemanager_path . $path);
                        $pieces[$i] = '<a href="' . $href . '">' . trim($v, '/') . '</a>';
                    } else {
                        $pieces[$i] = '<span>' . trim($v, '/') . '</span>';
                    }
                    $count--;
                }
                $topic_path = implode('/', $pieces);
            }

            echo $topic_path;

            ?>
        </div>
        <?php
        // check to see user isn't trying to move below the document_root
        if (substr(strtolower(str_replace('//', '/', $startpath . "/")), 0, $len) != strtolower(str_replace('//', '/', $filemanager_path . '/'))) {
            $modx->webAlertAndQuit($_lang["files_access_denied"]);
        }

        try {
            $mode = $_REQUEST['mode'] ?? '';
            $directory = $filesApi->relative($startpath);
            switch ($mode) {
                case 'unzip':
                    throw new \EvolutionCMS\Services\ManagerFiles\FileException('UNSUPPORTED_OPERATION', 'Распаковка архивов пока не входит в прототип.');
                case 'newfolder':
                    $filesApi->createDirectory($directory, $_REQUEST['name']); break;
                case 'newfile':
                    $name = \EvolutionCMS\Services\ManagerFiles\Policy::name($_REQUEST['name']);
                    $filesApi->writeText(($directory === '' ? '' : $directory . '/') . $name, '', null); break;
                case 'duplicate':
                    $name = \EvolutionCMS\Services\ManagerFiles\Policy::name($_REQUEST['newFilename']);
                    $filesApi->transfer($filesApi->relative($_REQUEST['path']), ($directory === '' ? '' : $directory . '/') . $name); break;
                case 'renameFolder':
                    $filesApi->rename($filesApi->relative($startpath . '/' . $_REQUEST['dirname']), $_REQUEST['newDirname']); break;
                case 'renameFile':
                    $filesApi->rename($filesApi->relative($_REQUEST['path']), $_REQUEST['newFilename']); break;
                case 'deletefolder':
                    $filesApi->delete($filesApi->relative($_REQUEST['folderpath']), true); break;
            }
        } catch (\EvolutionCMS\Services\ManagerFiles\FileException $error) {
            echo '<p class="warning">' . htmlspecialchars($error->getMessage(), ENT_QUOTES, 'UTF-8') . '</p>';
        }
        // End New Folder - Raymond


        if (strlen(MODX_BASE_PATH) < strlen($filemanager_path)) {
            $len--;
        }

        ?>
        <div class="table-responsive">
            <table id="FilesTable" class="table data">
                <thead>
                <tr>
                    <th><?= $_lang['files_filename'] ?></th>
                    <th style="width: 1%;"><?= $_lang['files_modified'] ?></th>
                    <th style="width: 1%;"><?= $_lang['files_filesize'] ?></th>
                    <th style="width: 1%;" class="text-nowrap"><?= $_lang['files_fileoptions'] ?></th>
                </tr>
                </thead>
                <?php
                extract(ls($startpath, compact('len', 'webstart_path', 'editablefiles', 'enablefileunzip', 'inlineviewablefiles', 'uploadablefiles', 'enablefiledownload', 'viewablefiles', 'protected_path', 'excludes')), EXTR_OVERWRITE);
                echo "\n\n\n";
                if ($folders == 0 && $files == 0) {
                    echo '<tr><td colspan="4"><i class="' . $_style['icon_folder'] . ' FilesDeletedFolder"></i> <span style="color:#888;cursor:default;"> ' . $_lang['files_directory_is_empty'] . ' </span></td></tr>';
                }
                ?>
            </table>
        </div>

        <div class="container">
            <p>
                <?php
                echo $_lang['files_directories'] . ': <b>' . $folders . '</b> ';
                echo $_lang['files_files'] . ': <b>' . $files . '</b> ';
                echo $_lang['files_data'] . ': <b><span dir="ltr">' . nicesize($filesizes) . '</span></b> ';
                echo $_lang['files_dirwritable'] . ' <b>' . (is_writable($startpath) == 1 ? $_lang['yes'] . '.' : $_lang['no']) . '.</b>'
                ?>
            </p>

            <?php
            if (((@ini_get("file_uploads") == true) || get_cfg_var("file_uploads") == 1) && is_writable($startpath)) {
                @ini_set("upload_max_filesize", $upload_maxsize ?? 0); // modified by raymond
                ?>

                <form name="upload" enctype="multipart/form-data" action="index.php" method="post">
                    <?php
                        echo csrf_field()->toHtml();
                    ?>
                    <input type="hidden" name="MAX_FILE_SIZE" value="<?= isset($upload_maxsize) ? $upload_maxsize : 3145728 ?>">
                    <input type="hidden" name="a" value="31">
                    <input type="hidden" name="path" value="<?= $startpath ?>">

                    <?php if (isset($information)) {
                        echo $information;
                    } ?>

                    <div id="uploader">
                        <input type="file" name="userfile[]" onchange="document.upload.submit();" multiple>
                        <a class="btn btn-secondary" href="javascript:;" onclick="document.upload.submit()"><?= $_lang['files_uploadfile'] ?></a>
                    </div>
                </form>
                <?php
            } else {
                echo "<p>" . $_lang['files_upload_inhibited_msg'] . "</p>";
            }
            ?>
            <div id="imageviewer"></div>
        </div>

    </div>
<?php

if (get_by_key($_REQUEST, 'mode') == "edit" || get_by_key($_REQUEST, 'mode') == "view") {
    ?>

    <div class="section" id="file_editfile">
        <div class="navbar navbar-editor"><?= $_REQUEST['mode'] == "edit" ? $_lang['files_editfile'] : $_lang['files_viewfile'] ?></div>
        <?php
        $filename = $_REQUEST['path'];
        $textFile = $filesApi->readText($filesApi->relative($filename));
        $buffer = $textFile['content'];
        // Log the change
        logFileChange('view', $filename);
        if ($buffer === false) {
            $modx->webAlertAndQuit("Error opening file for reading.");
        }
        ?>
        <form action="index.php" method="post" name="editFile">
            <?php
                echo csrf_field()->toHtml();
            ?>
            <input type="hidden" name="a" value="31" />
            <input type="hidden" name="mode" value="save" />
            <input type="hidden" name="file_version" value="<?= $textFile['version'] ?>" />
            <input type="hidden" name="path" value="<?= $_REQUEST['path'] ?>" />
            <table width="100%" border="0" cellspacing="0" cellpadding="0">
                <tr>
                    <td>
                        <textarea dir="ltr" name="content" id="content" class="phptextarea"><?= htmlentities($buffer, ENT_COMPAT, ManagerTheme::getCharset()) ?></textarea>
                    </td>
                </tr>
            </table>
        </form>
    </div>
    <?php
    $pathinfo = pathinfo($filename);
    switch ($pathinfo['extension']) {
        case "css":
            $contentType = "text/css";
            break;
        case "js":
            $contentType = "text/javascript";
            break;
        case "json":
            $contentType = "application/json";
            break;
        case "php":
            $contentType = "application/x-httpd-php";
            break;
        default:
            $contentType = 'htmlmixed';
    };
    $evtOut = $modx->invokeEvent('OnRichTextEditorInit', array(
        'editor' => 'Codemirror',
        'elements' => array(
            'content',
        ),
        'contentType' => $contentType,
        'readOnly' => $_REQUEST['mode'] == 'edit' ? false : true
    ));
    if (is_array($evtOut)) {
        echo implode('', $evtOut);
    }

}

