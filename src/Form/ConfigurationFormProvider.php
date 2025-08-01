<?php
/**
* 2007-2025 Piunoff.eu
*
* NOTICE OF LICENSE
*
*Licensed under the Open Software License version 3.0
*
*  @author    Deniss Piunoff <deniss@piunoff.eu>
*  @copyright 2007-2025 Piunoff.eu
*  @license   https://opensource.org/license/osl-3-0-php Licensed under the Open Software License version 3.0
*  @link      https://www.piunoff.eu
*/
namespace Bbminsync\Form;

if (!defined('_PS_VERSION_')) {
    exit;
}
use Module;
use Link;
//use Bbminsync; // Основной класс модуля для доступа к константам и l()

class ConfigurationFormProvider 
{
    private $module;
    private $link;

    public function __construct(Module $moduleInstance, Link $link)
    {
        $this->module = $moduleInstance;
        $this->link = $link;
    }

    /**
     * Возвращает определение полей для формы основных настроек.
     * @return array
     */
    public function getModuleSettingsFields(): array
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->module->l('Module Settings', 'configurationformprovider'),
                    'icon' => 'icon-cogs',
                ],
                'input' => [
                    [
                        'type' => 'select',
                        'label' => $this->module->l('Environment', 'configurationformprovider'),
                        'name' => \Bbminsync::CONFIG_ENVIRONMENT,
                        'options' => [
                            'query' => [
                                ['id' => \Bbminsync::ENV_SANDBOX, 'name' => $this->module->l('Sandbox (Testing)', 'configurationformprovider')],
                                ['id' => \Bbminsync::ENV_PRODUCTION, 'name' => $this->module->l('Production (Live)', 'configurationformprovider')],
                            ],
                            'id' => 'id',
                            'name' => 'name',
                        ],
                        'hint' => $this->module->l('Select the BigBuy API environment.', 'configurationformprovider'),
                    ],
                    [
                        'type' => 'text',
                        'label' => $this->module->l('API key', 'configurationformprovider'),
                        'name' => \Bbminsync::CONFIG_API_KEY,
                        'required' => true,
                        'col' => 4, // Ширина поля
                        'hint' => $this->module->l('Please insert your API key from BigBuy.', 'configurationformprovider'),
                    ],
                    [
                        'type' => 'select',
                        'label' => $this->module->l('Select language', 'configurationformprovider'),
                        'name' => \Bbminsync::CONFIG_LANG_ID,
                        // 'options' будут добавлены в контроллере, т.к. зависят от контекста
                        'hint' => $this->module->l('Main language for fetching data from BigBuy.', 'configurationformprovider'),
                    ],
                ],
                'submit' => [
                    'title' => $this->module->l('Save Module Settings', 'configurationformprovider'),
                    'class' => 'btn btn-default pull-right',
                    'name' => 'submitModuleSettings',
                ],
            ],
        ];
    }

    /**
     * Возвращает определение полей для формы управления категориями.
     * @return array
     */
    public function getCategoryManagementFields(): array
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->module->l('Category Settings', 'configurationformprovider'),
                    'icon' => 'icon-sitemap',
                ],
                'input' => [
                    [
                        'type' => 'select',
                        'label' => $this->module->l('Category selection', 'configurationformprovider'),
                        'name' => \Bbminsync::CONFIG_SELECTED_BIGBUY_CAT_IDS_JSON . '[]',
                        'multiple' => true,
                        'required' => false,
                        'class' => 'chosen',
                        // 'options' будут добавлены в контроллере
                        'desc' => $this->module->l('Select the BigBuy categories you want to create/update in your PrestaShop catalog.', 'configurationformprovider'),
                        'size' => 12,
                    ],
                ],
                'submit' => [
                    'title' => $this->module->l('Sync now', 'configurationformprovider'),
                    'class' => 'btn btn-primary pull-right',
                    'icon' => 'process-icon-refresh',
                    'name' => 'submitSyncCategories',
                ],
                'description' => $this->module->l('This tool creates new category in your PS catalog.', 'configurationformprovider'),
            ],
        ];
    }

    /**
     * Возвращает определение полей для формы настроек импорта товаров.
     * @param array $productFieldsDefinition Структура для чекбоксов фильтра товаров.
     * @return array
     */
    public function getProductImportSettingsFields(array $productFieldsDefinition): array
    {
        return [
            'form' => [
                'legend' => [
                    'title' => $this->module->l('Products Management & Filter', 'configurationformprovider'),
                    'icon' => 'icon-cubes',
                ],
                 'description' => $this->module->l('Select categories and fields for product import/update.', 'configurationformprovider'),
                'input' => array_merge(
                     [
                        [
                            'type' => 'select',
                            'label' => $this->module->l('Category selection', 'configurationformprovider'),
                            'name' => \Bbminsync::CONFIG_PRODUCT_IMPORT_CAT_IDS_JSON . '[]',
                            'multiple' => true,
                            'required' => false,
                            'class' => 'chosen',
                            // 'options' будут добавлены в контроллере
                            'desc' => $this->module->l('Add or update products in PS category you want.', 'configurationformprovider'),
                            'size' => 12,
                        ],
                     ],
                    $productFieldsDefinition // Чекбоксы добавляются здесь
                ),
                 'submit' => [
                    'title' => $this->module->l('Save Product Import Config', 'configurationformprovider'),
                    'class' => 'btn btn-default pull-right',
                    'name' => 'submitSaveProductConfig',
                 ],
            ],
        ];
    }

    /**
     * Возвращает определение полей для секции управления перевозчиками BigBuy.
     * @param array $bigBuyCarriersData Массив с данными о перевозчиках от BigBuy.
     * @return array Структура формы для HelperForm.
     */
    public function getCarrierManagementFields(array $bigBuyCarriersData = []): array
    {
        // Формируем URL для действия кнопки "Обновить"
        // Используем $this->module->name для корректного параметра 'configure'
        $configureQuery =['configure' => $this->module->name];
        $formActionUrl = $this->link->getAdminLink('AdminBbminsyncConfig', true, [], $configureQuery);

        // Генерируем HTML для секции с кнопкой
        $refreshButtonSectionHtml = '
            <form action="'.htmlspecialchars($formActionUrl).'" method="post" class="form-horizontal defaultForm">
                <div class="panel" id="bbcs_carriers_refresh_panel">
                    <div class="panel-heading">
                        <i class="icon-refresh"></i> '.$this->module->l('Update Carrier List From API', 'configurationformprovider').'
                    </div>
                    <div class="panel-body">
                      <p>'.$this->module->l('Click the button below to fetch/refresh the list of available carriers and their services from BigBuy API. The list will be displayed below.', 'configurationformprovider').'</p>
                    </div>
                    <div class="panel-footer">
                        <button type="submit" name="submitRefreshBigBuyCarriers" id="submitRefreshBigBuyCarriers" class="btn btn-primary pull-right">
                            <i class="icon-refresh"></i> '.$this->module->l('Fetch/Refresh BigBuy Carriers List', 'configurationformprovider').'
                        </button>
                    </div>
                </div>
            </form><br>'; // <br> для небольшого отступа перед таблицей

        $fields_form = [];
        $fields_form[0]['form'] = [
            'legend' => [
                'title' => $this->module->l('BigBuy Carrier Management', 'configurationformprovider'),
                'icon' => 'icon-truck',
            ],
            'input' => [
                [
                    'type' => 'html',
                    'name' => 'BBMINSYNC_CARRIERS_REFRESH_SECTION', // Уникальное имя для этого HTML блока
                    'html_content' => $refreshButtonSectionHtml, 
                ],
                [
                    'type' => 'html',
                    'name' => 'BBMINSYNC_CARRIERS_INFO',
                    'html_content' => '<p class="alert alert-info">'.$this->module->l('This section displays carriers available from BigBuy API. In a future step, you will be able to select and map them to your PrestaShop carriers here.', 'configurationformprovider').'</p>',
                ],
                [
                    'type' => 'html',
                    'name' => 'BBMINSYNC_CARRIERS_TABLE_DISPLAY',
                    'html_content' => $this->buildCarriersTableHtml($bigBuyCarriersData),
                ],
            ],
            // Мы не определяем здесь 'submit' для всей формы, так как кнопка "Refresh" находится в своем HTML
            // и будет обрабатываться через Tools::isSubmit('submitRefreshBigBuyCarriers') в postProcess контроллера.
        ];

        return $fields_form; // Возвращаем массив, содержащий одну форму
    }

    /**
     * Вспомогательный приватный метод для генерации HTML-таблицы перевозчиков.
     * (Этот метод остается таким же, как я показывал ранее, использующий $this->module->l())
     * @param array $carriersData
     * @return string
     */
    private function buildCarriersTableHtml(array $carriersData): string
    {
        if (empty($carriersData)) {
            return '<div class="alert alert-warning">'.$this->module->l('No carriers to display. Try fetching the list from BigBuy or check API logs.', 'configurationformprovider').'</div>';
        }

        $html = '<div class="panel"><div class="panel-heading"><i class="icon-list"></i> '.$this->module->l('Available Carrier Systems & Services from BigBuy', 'configurationformprovider').'</div>';
        $html .= '<table class="table table-bordered table-striped">';
        $html .= '<thead><tr>
                    <th>'.$this->module->l('BB Carrier ID', 'configurationformprovider').'</th>
                    <th>'.$this->module->l('Carrier Name', 'configurationformprovider').'</th>
                    <th>'.$this->module->l('Available Shipping Services', 'configurationformprovider').'</th>
                  </tr></thead>';
        $html .= '<tbody>';
        foreach ($carriersData as $carrier) {
            $html .= '<tr>';
            $html .= '<td>'.(isset($carrier['id']) ? htmlspecialchars($carrier['id'], ENT_QUOTES, 'UTF-8') : 'N/A').'</td>';
            $html .= '<td><strong>'.(isset($carrier['name']) ? htmlspecialchars($carrier['name'], ENT_QUOTES, 'UTF-8') : 'N/A').'</strong></td>';
            
            $servicesOutput = '<ul style="margin-bottom: 0; padding-left: 20px;">';
            if (isset($carrier['shippingServices']) && is_array($carrier['shippingServices']) && !empty($carrier['shippingServices'])) {
                foreach ($carrier['shippingServices'] as $service) {
                    $serviceName = isset($service['name']) ? htmlspecialchars($service['name'], ENT_QUOTES, 'UTF-8') : $this->module->l('Unnamed Service', 'configurationformprovider');
                    $serviceId = isset($service['id']) ? htmlspecialchars($service['id'], ENT_QUOTES, 'UTF-8') : 'N/A';
                    $serviceDelay = isset($service['delay']) ? htmlspecialchars($service['delay'], ENT_QUOTES, 'UTF-8') : '';
                    
                    $servicesOutput .= '<li>';
                    $servicesOutput .= $serviceName . ' (Service ID: '.$serviceId.')';
                    if ($serviceDelay) {
                        $servicesOutput .= ' - '.$this->module->l('Delay:', 'configurationformprovider').' '.$serviceDelay;
                    }
                    $servicesOutput .= '</li>';
                }
            } else {
                $servicesOutput .= '<li>'.$this->module->l('No specific services listed for this carrier system.', 'configurationformprovider').'</li>';
            }
            $servicesOutput .= '</ul>';
            $html .= '<td>'.$servicesOutput.'</td>';
            $html .= '</tr>';
        }
        $html .= '</tbody></table></div>'; // Закрываем .panel для таблицы
        return $html;
    }

     /**
      * Возвращает определение полей для формы действий и логов.
      * @param string $syncProductsActionUrl URL для кнопки "Sync Products Now".
      * @param string $clearLogsActionUrl URL для кнопки "Clear Logs".
      * @param string $cronInfoHtml HTML с информацией о CRON.
      * @return array
      */
    public function getActionsAndLogsFields(string $syncProductsActionUrl, string $clearLogsActionUrl, string $cronInfoHtml): array
    {
        // Используем input типа 'html' для кнопок-ссылок, чтобы избежать проблем с 'buttons' в разных версиях PS
        $buttonsHtml = '
            <div class="form-group">
                <div class="col-lg-9 col-lg-offset-3">
                    <a href="' . $syncProductsActionUrl . '" class="btn btn-success">
                        <i class="process-icon-refresh"></i> ' . $this->module->l('Sync Products Now', 'configurationformprovider') . '
                    </a>
                    &nbsp;
                    <a href="' . $clearLogsActionUrl . '" class="btn btn-warning">
                        <i class="process-icon-delete"></i> ' . $this->module->l('Clear Logs', 'configurationformprovider') . '
                    </a>
                </div>
            </div>';

        return [
            'form' => [
                'legend' => [
                    'title' => $this->module->l('Manual Actions & Logs', 'configurationformprovider'),
                     'icon' => 'icon-tasks'
                ],
                'input' => [
                     // Кнопки добавляем как HTML
                    ['type' => 'html', 'name' => 'bbminsync_action_buttons', 'html_content' => $buttonsHtml],
                    // Поля для логов
                    [
                        'type' => 'textarea',
                        'label' => $this->module->l('Sync log', 'configurationformprovider'),
                        'name' => 'sync_log_display', // Имя для поля (хотя оно readonly)
                        'readonly' => true,
                        'cols' => 100, 'rows' => 7,
                        // 'value' будет добавлено в контроллере
                        'hint' => $this->module->l('Shows messages from synchronization processes.', 'configurationformprovider'),
                    ],
                    [
                        'type' => 'textarea',
                        'label' => $this->module->l('API log', 'configurationformprovider'),
                        'name' => 'api_log_display',
                        'readonly' => true,
                        'cols' => 100, 'rows' => 7,
                        // 'value' будет добавлено в контроллере
                        'hint' => $this->module->l('Shows messages related to BigBuy API communication.', 'configurationformprovider'),
                    ],
                    // Информация о CRON
                    [
                        'type' => 'html',
                        'name' => 'cron_info',
                        'html_content' => $cronInfoHtml,
                    ]
                ],
                // Нет кнопки submit для этой формы
            ],
        ];
    }
}