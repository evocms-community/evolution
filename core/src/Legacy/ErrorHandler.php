<?php namespace EvolutionCMS\Legacy;

// this is the old error handler. Here for legacy, until i replace all the old errors.
class ErrorHandler
{

    /**
     * @var int
     */
    public $errorcode;
    /**
     * @var array
     */
    public $errors = array();
    /**
     * @var string
     */
    public $errormessage;

    /**
     * errorHandler constructor.
     */
    public function __construct()
    {

        $_lang = $this->includeLang('errormsg');

        $this->errors = array(
            0  => $_lang["No errors occured."],
            1  => $_lang["An error occured!"],
            2  => $_lang["Document's ID not passed in request!"],
            3  => $_lang["You don't have enough privileges for this action!"],
            4  => $_lang["ID passed in request is NaN!"],
            5  => $_lang["The document is locked!"],
            6  => $_lang["Too many results returned from database!"],
            7  => $_lang["Not enough/ no results returned from database!"],
            8  => $_lang["Couldn't find parent document's name!"],
            9  => $_lang["Logging error!"],
            10 => $_lang["Table to optimise not found in request!"],
            11 => $_lang["No settings found in request!"],
            12 => $_lang["The document must have a title!"],
            13 => $_lang["No user selected as recipient of this message!"],
            14 => $_lang["No group selected as recipient of this message!"],
            15 => $_lang["The document was not found!"],

            100 => $_lang["Double action (GET & POST) posted!"],
            600 => $_lang["Document cannot be it's own parent!"],
            601 => $_lang["Document's ID not passed in request!"],
            602 => $_lang["New parent not set in request!"],
            900 => $_lang["don't know the user!"], // don't know the user!
            901 => $_lang["wrong password!"], // wrong password!
            902 => $_lang["Due to too many failed logins, you have been blocked!"],
            903 => $_lang["You are blocked and cannot log in!"],
            904 => $_lang["You are blocked and cannot log in! Please try again later."],
            905 => $_lang["The security code you entered didn't validate! Please try to login again!"]
        );
    }

    /**
     * @param string $context
     * @return array
     */
    public function includeLang($context = 'common')
    {
        $modx = evolutionCMS();
        $context = trim($context, '/');
        if ($context === 'common') {
            return $modx['ManagerTheme']->getLexicon();
        }
        if ($context !== 'errormsg') {
            return [];
        }

        $lang = $modx->getConfig('manager_language', 'en');
        $locales = ['en'];
        if (is_string($lang) && $lang !== 'en' && isset(\EvolutionCMS\ManagerTheme::availableLanguages()[$lang])) {
            $locales[] = $lang;
        }

        $_lang = [];
        foreach ($locales as $locale) {
            $file = MODX_MANAGER_PATH . 'includes/lang/errormsg/' . $locale . '.inc.php';
            if (is_file($file)) {
                include $file;
            }
            $_lang = array_replace($_lang, $modx['translation.loader']->load($locale, 'errormsg'));
        }
        return $_lang;
    }

    /**
     * @param int $errorcode
     * @param string $custommessage
     */
    public function setError($errorcode, $custommessage = "")
    {
        $this->errorcode = $errorcode;
        $this->errormessage = $this->errors[$errorcode];
        if ($custommessage != "") {
            $this->errormessage = $custommessage;
        }
    }

    /**
     * @return int
     */
    public function getError()
    {
        return $this->errorcode;
    }

    /**
     * @return void
     */
    public function dumpError()
    {
        ?>
        <html>
        <head>
            <title>Evolution CMS :: Error</title>
            <meta http-equiv="Content-Type" content="text/html; charset=<?= htmlspecialchars(evo()->getConfig('modx_charset', 'UTF-8')) ?>">
            <script>
                function showError() {
                    alert(<?= json_encode($this->errormessage, JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>);
                    history.back(-1);
                }

                setTimeout("showError()", 10);
            </script>
        </head>
        <body>
        </body>
        </html>
        <?php
        exit;
    }
}
