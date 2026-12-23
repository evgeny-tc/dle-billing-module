<?php
/**
 * DLE Billing
 *
 * @link          https://github.com/evgeny-tc/dle-billing-module
 * @author        dle-billing.ru <evgeny.tc@gmail.com>
 * @copyright     Copyright (c) 2012-2025
 */

namespace Billing;

/**
 * Dashboard
 */
Class Dashboard
{
	use Core;

	private static self $instance;

	private static array $injected = [];

	private function __construct(){}
    private function __clone()    {}
    public function __wakeup()   {}

    /**
     * @throws \Exception
     */
    public static function Start(
		?\db $db = null,
		?array $config = null,
		?array $member_id = null,
		?int $_TIME = null,
		?string $dle_login_hash = null,
		?string $selected_language = null
	) : void
    {
		self::$injected = array_filter([
			'db' => $db,
			'config' => $config,
			'member_id' => $member_id,
			'_TIME' => $_TIME,
			'dle_login_hash' => $dle_login_hash,
			'selected_language' => $selected_language,
		], fn($v) => $v !== null);

        if ( empty(self::$instance) )
		{
            self::$instance = new self();
        }

        self::$instance->Loader();
    }

    /**
     * Current version
     */
    public string $version = '1.0.4';

	/**
	 * DLE config
	 * @var array
	 */
	public array $dle = [];

    /**
     * Остальные конфиги
     * @var array
     */
    public array $config = [];

	/**
	 * Пользователь
	 * @var array
	 */
	public array $member_id = [];

	/**
	 * Hash
	 * @var string
	 */
	public string $hash;

	/**
	 * Local time
	 * @var int
	 */
	public int $_TIME;

	/**
	 * Lang array
	 * @var array
	 */
	public array $lang = [];

	/**
	 * Некоторые запросы к БД
	 * @var object
	 */
	public object $LQuery;

	/**
	 * Плагины
	 * @var array
	 */
	public array $Plugins = [];

	/**
	 * Платежные системы
	 * @var array
	 */
	public array $Payments = [];

	/**
	 * Разделы меню
	 */
	protected array $section = [];

	/**
	 * Таблица
	 */
	protected array $list_table = [];

	/**
	 * Строки для таблицы настроек
	 */
	protected array $str_table = [];

    /**
     * @var string
     */
    public string $controller = '';

    /**
     * @var string
     */
    protected string $action = '';

    /**
     * Главный загрузчик
     * @throws \Exception
     */
	private function Loader() : void
	{
		$required = ['config', 'member_id', '_TIME', 'db', 'dle_login_hash'];

		foreach( $required as $key )
		{
			if( ! array_key_exists($key, self::$injected) )
			{
				throw new \RuntimeException('Billing: missing required dependency ' . $key);
			}
		}

		$config = self::$injected['config'];
		$member_id = self::$injected['member_id'];
		$_TIME = self::$injected['_TIME'];
		$db = self::$injected['db'];
		$dle_login_hash = self::$injected['dle_login_hash'];
		$selected_language = self::$injected['selected_language'] ?? '';

        $selected_language = preg_replace("/[^a-zA-Z0-9-_\s]/", "", trim( $selected_language ) );
		$this->lang 	= file_exists(MODULE_PATH . '/lang/' . $selected_language . '/admin.php') ? include MODULE_PATH . '/lang/' . $selected_language . '/admin.php' : include MODULE_PATH . '/lang/admin.php';
		$this->config 	= static::getConfig();

		$this->LQuery 	= new Database(
			$db,
			Database::safeField($this->config['fname'] ?? 'user_balance'),
			$_TIME
		);

		$this->dle 		= $config;
		$this->member_id = $member_id;

		$this->_TIME = $_TIME;
		$this->hash = $dle_login_hash;

		# Параметры страницы
		#
        $defaultRoute = explode('/', $this->config['start_admin']);

        $defaultRoute[0] = $defaultRoute[0] ?: 'main';
        $defaultRoute[1] = $defaultRoute[1] ?: 'main';

		$this->controller = isset($_GET['c']) ? preg_replace("/[^a-zA-Z0-9\s]/", "", trim( $_GET['c'] ) ) : $defaultRoute[0];
		$this->action = isset($_GET['m']) ? preg_replace("/[^a-zA-Z0-9\s]/", "", trim( $_GET['m'] ) ) : $defaultRoute[1];

        unset($defaultRoute[0], $defaultRoute[1]);

		$arrParams = [];
		$getParams = isset($_GET['p']) ? explode('/', $this->LQuery->db->safesql($_GET['p'])) : $defaultRoute;

		for( $i = 0; $i < count( $getParams ); $i++ )
		{
			$arrParams[$getParams[$i]] = $getParams[$i+1];
			$i++;
		}

		# Проверка версии
		#
		if( version_compare($this->version, $this->config['version']) )
		{
            $this->controller = 'upgrade';

			require_once MODULE_PATH . '/services/adm.upgrade.php';
		}

		# Подключение страницы
		#
        $serviceName = ucfirst($this->controller);

        if( class_exists("\\Billing\\Services\\Admin\\{$serviceName}") )
        {
            $service = new ("\\Billing\\Services\\Admin\\{$serviceName}");
        }
        else
        {
            throw new \Exception($this->lang['main_error_controller']);
        }

        $this->action .= 'Page';

		if( in_array($this->action, get_class_methods($service) ) )
		{
            if( property_exists($service, 'Dashboard') )
            {
                $service->Dashboard = $this;
            }

			echo $service->{$this->action}( $arrParams );

            return;
		}

        throw new \Exception($this->lang['main_error_method']);
	}

    /**
     * Панель с вкладками
     * @param array $tabs
     * @param string $footer
     * @param bool $slider
     * @param string $header_added_class
     * @return string
     */
	public function PanelTabs(
        array $tabs,
        string $footer = '',
        bool $slider = false,
        string $header_added_class = '') : string
	{
		$titles = '';
		$links = '';
		$contents = '';

		for( $i = 0; $i <= count($tabs); $i ++ )
		{
			if( empty($tabs[$i]['title']) ) continue;

            # Ссылка
            #
            if( isset($tabs[$i]['link']) )
            {
                $links .= '<li style="float: right"><a href="' . $tabs[$i]['link'] . '">' . $tabs[$i]['title'] . '</a></li>';

                continue;
            }

            # Форма поиска (popup)
            #
            if( isset($tabs[$i]['search']) )
            {
                $links .= '<li style="float: right">
                                <a data-toggle="modal" data-target="#advancedsearch_' . $i . '" href="#"> <i class="fa fa-search position-left"></i> ' . $tabs[$i]['title'] . '</a>
                          </li>';

                $contents .= '<div class="modal fade" id="advancedsearch_' . $i . '" name="advancedsearch_' . $i . '" role="dialog" aria-labelledby="advancedsearch_' . $i . 'Label">
                                <div class="modal-dialog modal-lg" role="document">
                                    <div class="modal-content">
                                        <form action="" method="post">
                                            <input type="hidden" name="user_hash" value="' . $this->hash . '" />
                                            <div class="modal-header ui-dialog-titlebar">
                                                <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">×</span></button>
                                                <span class="ui-dialog-title" id="newcatsLabel">' . $tabs[$i]['title'] . '</span>
                                            </div>
                                            <div class="modal-body">
                                                ' . $tabs[$i]['content'] . '
                                            </div>
                                            <div class="modal-footer">
                                                <button name="search_btn" class="btn bg-teal btn-sm btn-raised position-left legitRipple"><i class="fa fa-search position-left"></i>Показать</button>
                                                <button onclick="document.reload()" class="btn bg-danger btn-sm btn-raised legitRipple"><i class="fa fa-eraser position-left"></i>Сбросить поиск</button>
                                            </div>
                                        </form>
                                    </div>
                                </div>
                            </div>';

                continue;
            }

			$titles .= $i == 0
							? '<li class="active"><a href="#' . $tabs[$i]['id'] . '" data-toggle="tab">' . $tabs[$i]['title'] . '</a></li>'
							: '<li><a href="#' . $tabs[$i]['id'] . '" data-toggle="tab">' . $tabs[$i]['title'] . '</a></li>';

			$contents .= $i == 0
							  ? '<div class="tab-pane active" id="' . $tabs[$i]['id'] . '">' . $tabs[$i]['content'] . '</div>'
							  : '<div class="tab-pane" id="' . $tabs[$i]['id'] . '">' . $tabs[$i]['content'] . '</div>';
		}

		return '<div class="panel panel-default ' . ( $slider ? 'tab-panel-slider' : '' ) . '">
					<div class="panel-heading">
						<ul class="nav nav-tabs nav-tabs-solid ' . $header_added_class . '">
							' . $titles . '
							' . $links . '
						</ul>
					</div>
					<form action="" enctype="multipart/form-data" class="systemsettings" method="post">
						<div class="table-responsive">
							<div class="tab-content">
								' . $contents . '
							</div>
							' .  $footer . '
						</div>
					</form>
				</div>';
	}

    /**
     * Собрать меню
     * @param array|null $sections
     * @param bool $status
     * @return string
     */
	public function Menu( array|null $sections = [], bool $status = false ) : string
	{
		if( ! is_array( $sections ) or ! count( $sections ) ) return '<div style="text-align: center; padding: 40px">' . $this->lang['null'] . '</div>';

		$answer = '<div class="list-bordered">';
		$num = 0;

		for( $i = 0; $i < count($sections); $i++ )
		{
			if( empty($sections[$i]['title']) ) continue;

			$num ++;

			if( $num%2 != 0 )
			{
				 $answer .= '<div class="row">';
			}

			$answer .= '<div class="col-sm-6 media-list media-list-linked" ' . ( $status && $sections[$i]['on'] != '1' ? 'style="opacity: 0.5"': '' ) . '>
						  <a class="media-link" href="'. $sections[$i]['link'] .'">
							<div class="media-left"><img src="'. $sections[$i]['icon'] .'" onError="this.src=\'public/billing/icons/plugin.png\'" class="img-lg section_icon"></div>
							<div class="media-body">
								<h6 class="media-heading  text-semibold">'. $sections[$i]['title'] .'</h6>
								<span class="text-muted text-size-small">'. $sections[$i]['desc'] .'</span>
							</div>
						  </a>
						</div>';

			if( $num % 2 == 0 or $num == count($sections))
			{
				 $answer .= '</div>';
			}
		}

		return $answer . '</div>';
	}

    /**
     * Плашка инфо о плагине
     * @param string $path
     * @param string|null $link
     * @param string|null $styles
     * @return string
     */
	public function PanelPlugin( string $path, ?string $link = '', ?string $styles = 'float: right' ) : string
	{
		$ini = static::readInfoIni($path);
		$title = htmlspecialchars((string) ($ini['title'] ?? ''), ENT_QUOTES, 'UTF-8');
		$desc = (string) ($ini['desc'] ?? '');

        if( $link )
        {
            $icon = "<a href='{$link}' target='_blank' class='tip help_url'>
                        {$this->lang['help']} <img src='/public/billing/{$path}.png' onError=\"this.src='public/billing/icons/plugin.png'\" class='bt_icon' />
                     </a>";
        }
        else
        {
            $icon = "<img src='/public/billing/{$path}.png' onError=\"this.src='public/billing/icons/plugin.png'\" class='bt_icon' />";
        }

		return '<span style="text-align: left">' . $this->MakeMsgInfo(
                "<span style='float: right; text-align: left'>{$icon}</span><span style=\"font-size: 18px\">{$title}</span><br />{$desc}"
            ) . '</span>';
	}

	/**
	 * Build select
	 * @param array $options
	 * @param string $name
	 * @param array|string $selected
	 * @param bool $multiple
	 * @return string
	 */
	public function GetSelect(array $options, string $name, mixed $selected = [], bool $multiple = false) : string
	{
		$selected = is_array( $selected ) ? $selected : array( $selected );

		$output = "<select class=\"uniform\" name=\"$name\" " . ( $multiple ? "multiple" : "" ) . ">\r\n";

		foreach ( $options as $value => $description )
		{
			$output .= "<option value=\"$value\"";

			if( in_array( $value, $selected) )
			{
				$output .= " selected ";
			}
			$output .= ">$description </option>\n";
		}
		$output .= "</select> ";

		return $output;
	}

    /**
     * Чекбокс
     * @param string $name
     * @param bool $selected
     * @param string $value
     * @param bool $class
     * @return string
     */
	public function MakeCheckBox(string $name, mixed $selected = false, string $value = '1', bool $class = true ) : string
	{
		$selected = $selected ? "checked" : '';
		$class = $class ? "icheck" : '';

		return "<input class=\"$class\" type=\"checkbox\" name=\"$name\" value=\"$value\" {$selected}>";
	}

    /**
     * Чекбокс v2
     * @param string $name
     * @param $selected
     * @return string
     */
    public function MakeICheck(string $name, $selected) : string
    {
        $selected = $selected ? "checked" : "";

        return "<span style='text-align: center'>
					<input class=\"icheck\" type=\"checkbox\" name=\"" . $name . "\" id=\"" . $name . "\" value=\"1\" " . $selected . ">
				</span>";
    }

	/**
	 * Build button
	 * @param string $name
	 * @param string $title
	 * @param string $color
	 * @param bool $hash
	 * @return string
	 */
	public function MakeButton(string $name, string $title, string $color = 'bg-teal', bool $hash = true) : string
	{
		$hash = $hash ? "<input type=\"hidden\" name=\"user_hash\" value=\"" . $this->hash . "\" />" : "";

		return "<input class=\"btn btn-sm btn-raised legitRipple " . $color . "\" name=\"" . $name . "\" type=\"submit\" value=\"" . $title . "\">" . $hash;
	}

	/**
	 * Show info
	 * @param string $text
	 * @return string
	 */
	public function MakeMsgInfo(string $text) : string
	{
		return "<div class=\"well relative\">" . $text . "</div>";
	}

	/**
	 * Build date input
	 * @param string $name
	 * @param string $value
	 * @param string $style
	 * @param string $date
	 * @return string
	 */
	public function MakeCalendar(string $name, $value = '', string $style = '', string $date = 'calendardate') : string
	{
		$style = $style ? "style='$style'" : "";

		return "<input data-rel=\"" . $date . "\" type=\"text\" name=\"" . $name . "\" id=\"" . $name . "\" value=\"" . $value . "\" class=\"form-control\" " . $style . ">";
	}

    /**
     * Footer part
     * @param string $text
     * @param string|null $right_text
     * @return string
     */
	public function ThemePadded( string $text, ?string $right_text = '' ) : string
	{
        $right_text = $right_text ? '<div style="float: right; margin: 7px">' . $right_text . '</div>' : '';

		return "<div class=\"panel-footer\"> ". $text . $right_text ." </div>";
	}

    /**
     * Заглушка страницы
     * @param string $title
     * @param string $text
     * @param string $link
     * @param string $class_status
     * @param bool $show_progress
     * @return void
     */
    public function ThemeMsg(
        string $title,
        string $text,
        string $link = '',
        string $class_status = 'success',
        bool $show_progress = false ) : void
	{
        $return = '';
        $disabled = '';

		$this->ThemeEchoHeader();

		$linkText = $link && $link != 'javascript:history.back()' ? $this->lang['main_next'] : $this->lang['main_back'];

        if( $show_progress )
        {
            $return = "<script>
                        $( document ).ready(function() {
                            BillingJS.progressBtn($('.btn-progress'));
                        });
                    </script>";
            $disabled = 'onclick="return false;" disabled="1"';
        }

        $return .= $this->getAlertMsg(
            $title,
            $text,
            $class_status,
            $link,
            $disabled,
            $linkText
        );

		echo $return . $this->ThemeEchoFoother();

		if( self::workspaceReady() )
		{
			self::finishAdmin();
		}

		die();
	}

    /**
     * Alert
     * @param string $title
     * @param string $text
     * @param string $class_status
     * @param string $link
     * @param string $disabled
     * @param string $linkText
     * @return string
     */
    public function getAlertMsg(string $title, string $text, string $class_status = '', string $link = '', string $disabled = '', string $linkText = '') : string
    {
        $link_block = '';

        if( $linkText )
        {
            $link_block = <<<HTML
                                <div class="panel-footer">
									<div class="text-center">
										<a class="btn btn-sm bg-teal btn-raised position-left legitRipple btn-progress" href="{$link}" {$disabled}>{$linkText}</a>
									</div>
								</div>
HTML;

        }

        return <<<HTML
						<div class="content">
							<div class="alert alert-{$class_status} alert-styled-left alert-arrow-left alert-component message_box">
								<h4>{$title}</h4>
								<div class="panel-body">
									<table width="100%">
										<tbody><tr>
											<td height="80" class="text-center">{$text}</td>
										</tr>
									</tbody></table>
								</div>
								{$link_block}
							</div>
						</div>
HTML;
    }

	/**
	 * Сохранить config
	 * @param string $file
	 * @param array $array
	 * @return void
	 */
	public function SaveConfig( string $file, array $array )  : void
	{
		$handler = fopen( MODULE_DATA . '/' . $file . '.php', "w" );

		fwrite( $handler, "<?php \n\n" );
        fwrite( $handler, "return array \n" );
        fwrite( $handler, "( \n" );

		foreach ( $array as $name => $value )
		{
			$value = str_replace( "{", "&#123;", $value );
			$value = str_replace( "}", "&#125;", $value );
			$value = str_replace( "$", "&#036;", $value );
			$value = str_replace( '"', '&quot;', $value );

			$name = str_replace( "$", "&#036;", $name );
			$name = str_replace( "{", "&#123;", $name );
			$name = str_replace( "}", "&#125;", $name );
			$name = str_replace( '"', '&quot;', $name );

			fwrite( $handler, "'{$name}' => \"{$value}\",\n\n" );
		}

		fwrite( $handler, ");\n\n?>" );
		fclose( $handler );

		@unlink( ENGINE_DIR . "/cache/system/billing.php" );
	}

	/**
	 * Таблица настроек
	 * @return string
	 */
	public function ThemeParserStr() : string
	{
		if( ! $this->str_table ) return '';

		$answer = "<table width=\"100%\" class=\"table table-striped\">";

        foreach ($this->str_table as $row)
        {
            $answer .= "<tr>
							<td class=\"col-xs-6 col-sm-6 col-md-7\">
								<h6 class=\"media-heading text-semibold\">" . $row['title'] . "</h6>
								<span class=\"text-muted text-size-small hidden-xs\">" . $row['desc'] . "</span>
							</td>
							<td class=\"col-xs-6 col-sm-6 col-md-5\">" . $row['field'] . "</td>
						</tr>";
        }

		$answer .= "</table>";

		$this->str_table = [];

		return $answer;
	}

    /**
     * Таблица
     * @param string $id
     * @param string $other_tr
     * @param int|bool $row_key
     * @param string $added_table_class
     * @return string
     */
    public function ThemeParserTable( string $id = '', string $other_tr = '', int|bool $row_key = false, string $added_table_class = '' ) : string
    {
        if( ! $this->list_table )
        {
            return '';
        }

        $table = "<table width=\"100%\" class=\"table table-striped table-xs table-hover {$added_table_class}\" ".( ( $id ) ? 'id="'.$id.'"':'' ).">";

        foreach ($this->list_table as $iter => $row)
        {
            $row_content = '';

            foreach( $row as $td )
            {
                $row_content .= ( $iter == 0 ) ? $td : "<td>" . $td . "</td>";
            }

            if( $iter == 0 )
            {
                $row_content = "<thead>{$row_content}</thead>";
            }

            $key = $row_key !== false ? 'id="' . preg_replace("/[^a-zA-Z0-9\s]/", "", trim( $row[$row_key] ) ) . '"' : '';

            $table .= "<tr {$key}>" . $row_content . "</tr>";
        }

        $this->list_table = [];

        $table .= $other_tr;
        $table .= "</table>";

        return $table;
    }

	/**
	 * Add row in table
	 * @param array $array
	 * @return void
	 */
	public function ThemeAddTR( array $array ) : void
	{
		$this->list_table[] = $array;
	}

    /**
     * Add row in setting lines
     * @param string $title
     * @param string $desc
     * @param string|null $field
     * @return void
     */
	public function ThemeAddStr(string $title, string $desc = '', ?string $field = '') : void
	{
		$this->str_table[] = [
            'title' => $title,
            'desc' => $desc,
            'field' => $field
        ];
	}

    /**
     * User-panel
     * @param string $login_orig
     * @return string
     */
	public function ThemeInfoUser( string $login_orig ) : string
	{
        $login = urlencode( $login_orig );

		return "<div class='btn-group'>
					<a href='{$this->dle['http_home_url']}user/{$login}/' target='_blank'>
					    <i class='fa fa-user' style='margin-left: 10px; margin-right: 5px; vertical-align: middle'></i>
					</a>
					<a href='#' target='#_blank' data-toggle='dropdown' data-original-title='{$this->lang['history_user']}' class='status-info tip'>
					    <b>{$login_orig}</b>
					</a>
					<ul class='dropdown-menu text-left'>
						<li>
                            <a href='?mod=billing&c=statistics&m=users&p=user/{$login}'>
                                <i class='fa fa-bar-chart'></i> {$this->lang['user_stats']}
						    </a>
						</li>
						<li>
						    <a href='?mod=billing&c=transactions&p=user/{$login}'>
						        <i class='fa fa-money'></i> {$this->lang['user_history']}
						    </a>
						</li>
						<li>
						    <a href='?mod=billing&c=refund&p=user/{$login}'>
						        <i class='fa fa-credit-card'></i> {$this->lang['user_refund']}
						    </a>
						</li>
						<li>
						    <a href='?mod=billing&c=invoice&p=user/{$login}'>
						        <i class=\"fa fa-folder-open-o\"></i> {$this->lang['user_invoice']}
						    </a>
						</li>
						<li class=\"divider\"></li>
						<li>
						    <a href='?mod=billing&c=users&login={$login}'>
						        <i class='fa fa-money'></i> {$this->lang['user_balance']}
						    </a>
						</li>
					</ul>
				</div>";
	}

	/**
	 * Доп.поля пользователя
	 * @return string[]
	 */
	public function ThemeInfoUserXfields() : array
	{
        $list = [
            '' => ''
        ];

        if( file_exists( ENGINE_DIR . '/data/userxfields.json' ) )
        {
            $data = file_get_contents( ENGINE_DIR . '/data/userxfields.json' );
            $arData = json_decode( $data, true );

            if( is_array( $arData['fields'] ) )
            {
                foreach( $arData['fields'] as $key => $row )
                {
                    $list[$key] = $row['description'];
                }
            }
        }

		return $list;
	}

    /**
     * Платежная система - панель информации
     * @param array|null $info
     * @return string
     */
	public function ThemeInfoBilling( ?array $info = [] ) : string
	{
		if( ! isset($info['config']['title']) ) return '';

		$status = $info['config']['status']
					? "<a style=\"cursor: default; color: green\"> " . $this->lang['pay_status_on'] . "</a>" :
					"<a style=\"cursor: default; color: red\"> " . $this->lang['pay_status_off'] . "</a>";

		return "<div class=\"btn-group\">

					" . ( $info['config']['status']
							? "<i class=\"fa fa-toggle-on\" style=\"margin-left: 10px; margin-right: 5px; vertical-align: middle\"></i>"
							: "<i class=\"fa fa-toggle-off\" style=\"margin-left: 10px; margin-right: 5px; vertical-align: middle\"></i>" ) . "

					<a href=\"#\" target=\"_blank\" data-toggle=\"dropdown\" data-original-title=\"". $this->lang['pay_name'] ."\" class=\"status-info tip\"><b>{$info['title']}</b></a>
						<ul class=\"dropdown-menu text-left\">
							<li>{$status}</li>
							<li><a style=\"cursor: default\"> " . \Billing\Api\Balance::Init()->Convert(1) . " " . \Billing\Api\Balance::Init()->Declension( $this->BalanceUser ) . " = {$info['config']['convert']} {$info['config']['currency']}</a></li>
						</ul>
				</div>";
	}

	/**
	 * DLE 22 registers admin screens through the third echoheader() argument.
	 */
	public static function workspaceReady() : bool
	{
		return function_exists('echoheader')
			&& function_exists('echofooter')
			&& (new \ReflectionFunction('echoheader'))->getNumberOfParameters() >= 3;
	}

	/**
	 * Billing routes accepted by the DLE 22 workspace router.
	 * @return array|false
	 */
	public static function adminScreen( bool $install = false ) : array|false
	{
		if( ! self::workspaceReady() )
		{
			return false;
		}

		$params = [
			'c', 'm', 'p', 'login', 'period', 'from', 'to', 'user_hash',
			'coinspay', 'coinspay_action', 'coinspay_hash', 'coinspay_row', 'term'
		];

		if( $install )
		{
			$params[] = 'step';
			$params[] = 'install';
		}

		return [
			'get' => [''],
			'post' => [''],
			'params' => $params
		];
	}

	/**
	 * Close a DLE 22 billing screen. Workspace POST must answer success, GET answers content.
	 */
	public static function finishAdmin() : void
	{
		global $admin_content, $admin_view, $admin_level;

		if( ! self::workspaceReady() || empty($admin_view) )
		{
			return;
		}

		if( ! empty($admin_content) && (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') )
		{
			if( ob_get_level() !== (int) $admin_level + 1 )
			{
				admin_reply('error', ['reason' => 'screen'], 500);
			}

			admin_reply('success', ['billing' => ob_get_clean()]);
		}

		echofooter();
	}

	/**
	 * Redirect that the DLE 22 workspace can open.
	 */
	public static function redirectAdmin( string $url ) : void
	{
		global $admin_content, $config;

		if( self::workspaceReady() && ! empty($admin_content) )
		{
			$target = $url;

			if( str_starts_with($target, '?') )
			{
				$target = $config['admin_path'] . $target;
			}
			elseif( str_starts_with($target, '/') )
			{
				$target = ltrim($target, '/');
			}

			$normalized = admin_url($target);
			admin_reply('redirect', ['url' => $normalized ?: $target]);
		}

		header('Location: ' . $url);
		exit;
	}

	/**
	 * Header
	 * @param string $section_name
	 * @return void
	 */
	public function ThemeEchoHeader( string $section_name = '' ) : void
	{
		$screen = self::adminScreen();

		if( ! $screen )
		{
			ob_start();
		}

		$JSmenu = '';

		$Topmenu = $this->adminCrumbs( $section_name );

		foreach( ['coupons', 'transactions', 'statistics', 'invoice', 'users'] as $name )
		{
			$JSmenu .= $this->controller == $name
							? '<li class="active"><a href="?mod=billing&c='.$name.'"> &raquo; '.$this->lang[$name.'_title'].'</a></li>'
							: '<li><a href="?mod=billing&c='.$name.'"> &raquo; '.$this->lang[$name.'_title'].'</a></li>';
		}

	    foreach( $this->Plugins() as $name => $config )
		{
            if( ! isset($config['config']['status']) or ! intval($config['config']['status']) )
            {
                continue;
            }

			$JSmenu .= $this->controller == $name
								? '<li class="active"><a href="?mod=billing&c='.$name.'"> &raquo; '.$config['title'].'</a></li>'
								: '<li><a href="?mod=billing&c='.$name.'"> &raquo; '.$config['title'].'</a></li>';
		}

		$JSmenu = "<ul>" . $JSmenu . "</ul>";

        $JSmenu = "$('li .active').after('{$JSmenu}');
					$('.curmod > ul').css('display', 'block'); console.log('shpw');
					$('a[title=\"Просмотр сайта\"]').attr('href', '/{$this->config['page']}.html');			
					$('.curmod').addClass('active');";

        if( $this->config['hide_menu'] )
        {
            $JSmenu .= "$('.navigation-main > li').filter(':not(:nth-child(2),:first-child,:last-child)').hide();";
        }

		$headerTitle = "<div style=\"line-height: 1.2384616;\">
						<span class=\"text-semibold\">{$this->lang['title']}</span> <br />
						<span style=\"font-size: 11px\">{$this->lang['desc']} {$this->config['version']}</span>
					</div>";

		$billingCss = @filemtime( ROOT_DIR . '/public/billing/styles.css' ) ?: time();
		$billingJs = @filemtime( ROOT_DIR . '/public/billing/core.js' ) ?: time();
		$admin22Js = @filemtime( ROOT_DIR . '/public/billing/admin22.js' ) ?: time();
		$cacheId = $this->dle['cache_id'] ?? '1';

		$styles = [
			'public/billing/fontawesome/styles.min.css',
			'public/billing/styles.css?v=' . $billingCss
		];
		$scripts = [
			'public/js/jquery.js?v=' . $cacheId,
			'public/billing/admin22.js?v=' . $admin22Js,
			'public/billing/highcharts.js?v=' . $cacheId,
			'public/billing/accessibility.js?v=' . $cacheId,
			'public/billing/jquery.slidereveal.min.js?v=' . $cacheId,
			'public/billing/core.js?v=' . $billingJs,
			'public/billing/statistics.js?v=' . $cacheId
		];

		if( $screen )
		{
			global $css_array, $js_array;

			foreach( $styles as $style )
			{
				$css_array[] = $style;
			}

			foreach( $scripts as $script )
			{
				$js_array[] = $script;
			}

			$breadcrumb = echoheader( $headerTitle, $Topmenu, $screen );
		}
		else
		{
			$breadcrumb = echoheader( $headerTitle, $Topmenu );
		}

		foreach( $styles as $style )
		{
			echo "<link href=\"{$style}\" media=\"screen\" rel=\"stylesheet\" type=\"text/css\" />";
		}

		foreach( $scripts as $script )
		{
			echo '<script src="' . $script . '"></script>';
		}

		echo '<script type="text/javascript">
			  setTimeout(() => {
                  if (!window.jQuery) return;
                  jQuery(document).ready(function(){'.$JSmenu.'});
                }, 200);
			  </script>';

		if( $breadcrumb )
		{
			echo '<div class="billing-crumbs">' . $breadcrumb . '</div>';
		}
	}

	/**
	 * Хлебные крошки админки
	 * @param string $section_name
	 * @return array
	 */
	private function adminCrumbs( string $section_name = '' ) : array
	{
		$root = $this->lang['desc'] ?: 'DLE-Billing';
		$crumbs = ['?mod=billing' => $root];

		if( $section_name === '' )
		{
			$section_name = $this->fallbackSectionTitle();
		}

		$section_name = trim( strip_tags( $section_name ) );

		if( $this->controller === 'statistics' )
		{
			$tab = preg_replace( '/[^a-z]/', '', (string) ( $_GET['m'] ?? '' ) );
			$tabs = [
				'conversion' => trim( strip_tags( $this->lang['statistics_conversion_title'] ) ),
				'billings' => trim( strip_tags( $this->lang['statistics_2_title'] ) ),
				'plugins' => trim( strip_tags( $this->lang['statistics_3_title'] ) ),
				'users' => trim( strip_tags( $this->lang['statistics_4_title'] ) ),
				'clean' => trim( strip_tags( $this->lang['statistics_5_title'] ) ),
			];

			if( $tab !== '' && isset( $tabs[$tab] ) )
			{
				$user = '';

				if( $tab === 'users' && preg_match( '~(?:^|/)user/([^/]+)~', rawurldecode( (string) ( $_GET['p'] ?? '' ) ), $match ) )
				{
					$user = trim( $match[1] );
				}

				$crumbs['?mod=billing&c=statistics'] = $this->lang['menu_5'];

				if( $user !== '' )
				{
					$crumbs['?mod=billing&c=statistics&m=users'] = $tabs['users'];
					$crumbs[] = $user;
				}
				else
				{
					$crumbs[] = $tabs[$tab];
				}

				return $crumbs;
			}
		}

		if( $this->controller === 'users' )
		{
			$login = trim( (string) ( $_GET['login'] ?? '' ) );

			if( $login !== '' )
			{
				$crumbs['?mod=billing&c=users'] = $section_name ?: $this->lang['menu_3'];
				$crumbs[] = $login;

				return $crumbs;
			}
		}

		if( $section_name !== '' && $section_name !== $root )
		{
			$crumbs[] = $section_name;
		}

		return $crumbs;
	}

	/**
	 * Название раздела, если страница не передала его явно
	 * @return string
	 */
	private function fallbackSectionTitle() : string
	{
		$mode = preg_replace( '/[^a-zA-Z0-9]/', '', (string) ( $_GET['m'] ?? '' ) );

		return match( $this->controller )
		{
			'main' => match( true )
			{
				$this->action === 'settingsPage' || $mode === 'settings' => $this->lang['menu_1'],
				$this->action === 'logPage' || $mode === 'log' => $this->lang['main_log'],
				default => '',
			},
			'transactions' => $this->lang['menu_2'],
			'users' => $this->lang['menu_3'],
			'invoice' => $this->lang['menu_4'],
			'statistics' => $this->lang['menu_5'],
			'coupons' => $this->lang['coupons']['menu']['name'],
			default => (string) ( $this->Plugins()[$this->controller]['title'] ?? '' ),
		};
	}

	/**
	 * Footer
	 * @return string
	 */
	public function ThemeEchoFoother() : string
	{
		global $is_loged_in, $skin_footer, $skin_not_logged_footer;

		if( self::workspaceReady() )
		{
			return '';
		}

		$skin_footer = preg_replace('~<div class=\"footer text-muted text-size-small\">\s+(.*?)\s+<\/div>~s', "<div class=\"footer text-muted text-size-small\">&copy 2026 <a href=\"https://dle-billing.ru/\" target=\"_blank\">dle-billing.ru</a></div>", $skin_footer);

		if( $is_loged_in )
        {
            return $skin_footer;
        }

        return $skin_not_logged_footer;
	}

	/**
	 * Content
	 * @param string $title
	 * @param string $toolbar
	 * @return string
	 */
	public function ThemeHeadStart( string $title, string $toolbar = '' ) : string
	{
		return "<div class=\"panel panel-default\">
					<div class=\"panel-heading\">
						{$title}
						<div class=\"heading-elements\">
							<ul class=\"icons-list\">
								{$toolbar}
							</ul>
						</div>
					</div>

					<div class=\"table-responsive\">

					<form action=\"\" enctype=\"multipart/form-data\" method=\"post\" name=\"frm_billing\" >";
	}

	/**
	 * Footer content
	 * @return string
	 */
	public function ThemeHeadClose() : string
	{
		return "		</form>
					</div>
				</div>";
	}

    /**
     * @return string
     */
    public static function debugInfo() : string
    {
        $debug = 'v.' . self::$instance->version . " (vs " . self::$instance->config['version'] .")\n";
        $debug .= 'default routing: ' . self::$instance->config['start_admin'] . "\n";
        $debug .= 'controller: ' . self::$instance->controller . "\n";
        $debug .= 'action: ' . self::$instance->action . "\n";

        return '<pre style="text-align: left">' . $debug . '</pre>';
    }
}
