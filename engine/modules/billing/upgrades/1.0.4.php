<?php

$_version = '1.0.4';

$newConfig = $this->Dashboard->config;
$newConfig['version'] = $_version;

if( isset($_REQUEST['install']) )
{
    $this->Dashboard->SaveConfig("config", $newConfig );

    $this->Dashboard->ThemeMsg(
        title: $this->Dashboard->lang['ok'],
        text: $this->Dashboard->lang['upgrade_ok'] . $_version,
        link: '?mod=billing',
        show_progress: true
    );
}

$this->Dashboard->ThemeEchoHeader();

$Content = $this->Dashboard->ThemeHeadStart( $this->Dashboard->lang['upgrade_title'] . $_version );

$Content .= $this->Dashboard->ThemePadded( $this->Dashboard->MakeButton("install", $this->Dashboard->lang['main_next'], "blue") );

$Content .= $this->Dashboard->ThemeHeadClose();
$Content .= $this->Dashboard->ThemeEchoFoother();

echo $Content;
