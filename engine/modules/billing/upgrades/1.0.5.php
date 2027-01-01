<?php

$_version = '1.0.5';

# Хеш перевода Nano (64 символа) записывается в реквизиты плательщика, раньше поле было на 40
#
$tableSchema = [
    "ALTER TABLE `" . USERPREFIX . "_billing_invoice` MODIFY `invoice_payer_requisites` varchar(64) NOT NULL;",
];

$newConfig = $this->Dashboard->config;
$newConfig['version'] = $_version;

if( isset($_REQUEST['install']) )
{
    foreach( $tableSchema as $sqlquery )
    {
        try
        {
            $this->Dashboard->LQuery->db->query($sqlquery);
        }
        catch ( \Exception $e )
        {
            // The column may already be wide enough, continue
        }
    }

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

$Content .= "<div class='quote' style='margin: 10px'><b>" . $this->Dashboard->lang['upgrade_wsql'] . "</b>
    <pre>" . implode("\n", $tableSchema) . "</pre>
</div>";

$Content .= $this->Dashboard->ThemePadded( $this->Dashboard->MakeButton("install", $this->Dashboard->lang['main_next'], "blue") );

$Content .= $this->Dashboard->ThemeHeadClose();
$Content .= $this->Dashboard->ThemeEchoFoother();

echo $Content;
