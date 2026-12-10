<?php

namespace EvolutionCMS\Installer\Install;

use Illuminate\Database\Seeder;

class SiteContentTableSeeder extends Seeder
{

    /**
     * Auto generated seed file
     *
     * @return void
     */
    public function run()
    {
        global $install_language;

        $language = $install_language ?? 'en';
        $localized = ['en', 'ru', 'be', 'uk', 'nl', 'it', 'fr', 'de', 'es'];
        $contentLanguage = in_array($language, $localized, true) ? $language : 'en';
        $isRu = in_array($language, ['ru', 'be', 'uk'], true);

        \DB::table('site_content')->delete();

        $resource = \EvolutionCMS\Models\SiteContent::create(
            [
                'type'            => 'document',
                'contentType'     => 'text/html',
                'pagetitle'       => $this->lang('welcome_page_pagetitle', 'Installation Complete!'),
                'longtitle'       => $this->lang('welcome_page_longtitle', 'Welcome to Evolution CMS'),
                'description'     => '',
                'alias'           => 'welcome',
                'link_attributes' => '',
                'published'       => 1,
                'pub_date'        => 0,
                'unpub_date'      => 0,
                'parent'          => 0,
                'isfolder'        => 0,
                'introtext'       => '',
                'content'         => $this->renderWelcomePage($isRu, $contentLanguage),
                'richtext'        => 0,
                'template'        => 1,
                'searchable'      => 1,
                'cacheable'       => 1,
                'createdby'       => 1,
                'createdon'       => 1130304721,
                'editedby'        => 1,
                'editedon'        => 1130304927,
                'deleted'         => 0,
                'deletedon'       => 0,
                'deletedby'       => 0,
                'publishedon'     => 1130304721,
                'publishedby'     => 1,
                'menutitle'       => $this->lang('welcome_page_menutitle', 'Welcome'),
                'hide_from_tree'  => 0,
                'privateweb'      => 0,
                'privatemgr'      => 0,
                'content_dispo'   => 0,
                'hidemenu'        => 0,
                'alias_visible'   => 1,

            ]);
        $resource->save();

    }

    /**
     * Render the welcome page content using installer language strings.
     *
     * @param bool $isRu
     * @param string $contentLanguage
     * @return string
     */
    protected function renderWelcomePage(bool $isRu, string $contentLanguage): string
    {
        $template = dirname(__DIR__, 2) . '/welcome.tpl';

        if (!is_file($template)) {
            return '<h3>' . $this->lang('welcome_page_heading', 'Installation Complete!') . '</h3>'
                . '<p>' . $this->lang('welcome_page_intro', 'Welcome to Evolution CMS') . '</p>';
        }

        $logo = (defined('MGR_DIR') ? MGR_DIR : 'manager')
            . '/media/style/default/images/misc/logo-navbar-white.png';

        return strtr(file_get_contents($template), [
            '{{lang}}'                => $contentLanguage,
            '{{logo}}'                => $logo,
            '{{heading}}'             => $this->lang('welcome_page_heading', 'Installation Complete!'),
            '{{intro}}'               => $this->lang('welcome_page_intro', 'Welcome to Evolution CMS'),
            '{{join_heading}}'        => $this->lang('welcome_page_join_heading', 'Join us and start a new site with Evolution CMS!'),
            '{{join_text}}'           => $this->lang('welcome_page_join_text', 'The Evolution CMS community is a great starting point for learning everything about Evolution CMS, or you can explore excellent learning resources (tutorials, blogs and videos).'),
            '{{docs_url}}'            => $isRu ? 'https://docs.evocms.ru' : 'https://docs.evo-cms.com',
            '{{docs_title}}'          => $this->lang('welcome_page_docs_title', 'Documentation'),
            '{{docs_text}}'           => $this->lang('welcome_page_docs_text', 'How it works, snippet reference, examples'),
            '{{community_url}}'       => $isRu ? 'https://community.evocms.ru' : 'https://forum.evo-cms.com',
            '{{community_title}}'     => $this->lang('welcome_page_community_title', 'Community Site'),
            '{{community_text}}'      => $this->lang('welcome_page_community_text', 'Ready-made add-ons, quick solutions, Q&A'),
            '{{video_title}}'         => $this->lang('welcome_page_video_title', 'Video Tutorials'),
            '{{video_text}}'          => $this->lang('welcome_page_video_text', 'YouTube channel with video tutorials'),
            '{{chat_title}}'          => $this->lang('welcome_page_chat_title', 'Community Chat'),
            '{{chat_text}}'           => $this->lang('welcome_page_chat_text', 'Community channel on Telegram'),
            '{{year}}'                => date('Y'),
        ]);
    }

    /**
     * Get a localized installer string with an English fallback.
     *
     * @param string $key
     * @param string $default
     * @return string
     */
    protected function lang(string $key, string $default): string
    {
        global $_lang;

        return isset($_lang[$key]) && $_lang[$key] !== '' ? $_lang[$key] : $default;
    }
}
