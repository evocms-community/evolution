<!-- modules -->
<?php
if( ! defined('IN_MANAGER_MODE') || IN_MANAGER_MODE !== true) {
    die("<b>INCLUDE_ORDERING_ERROR</b><br /><br />Please use the EVO Content Manager instead of accessing this file directly.");
}

if (isset($resources->items['site_modules'])) { ?>
    <div class="tab-page" id="tabModules">
        <h2 class="tab"><i class="<?= $_style['icons_modules'] ?>"></i> <?= $_lang["modules"] ?></h2>
        <script type="text/javascript">tpResources.addTabPage(document.getElementById('tabModules'))</script>

        <div id="modules-info" class="msg-container" style="display:none">
            <div class="element-edit-message-tab"><?= $_lang['module_msg'] ?></div>
            <p class="viewoptions-message"><?= $_lang['view_options_msg'] ?></p>
        </div>

        <div id="_actions">
            <form class="btn-group form-group form-inline">
                <div class="input-group input-group-sm">
                    <input class="form-control filterElements-form" type="text" size="30" placeholder="<?= $_lang['element_filter_msg'] ?>" id="site_modules_search" />
                    <div class="input-group-btn">
                        <?php if ($modx->hasPermission('new_module')) { ?>
                            <a class="btn btn-success" href="index.php?a=107"><i class="<?= $_style["actions_new"] ?>"></i> <span><?= $_lang['new_module'] ?></span></a>
                        <?php } ?>
                        <a class="btn btn-secondary" href="javascript:;" id="modules-help"><i class="<?= $_style["actions_help"] ?>"></i> <span><?= $_lang['help'] ?></span></a>
                        <a class="btn btn-secondary switchform-btn" href="javascript:;" data-target="switchForm_site_modules"><i class="fa fa-bars"></i> <span><?= $_lang['btn_view_options'] ?></span></a>
                    </div>
                </div>
            </form>
        </div>

        <?= renderViewSwitchButtons('site_modules') ?>

        <?= createResourceList('site_modules', $resources) ?>

        <script>
            initQuicksearch('site_modules_search', 'site_modules')
            initViews('mod', 'modules', 'site_modules')
        </script>
    </div>
<?php } ?>
