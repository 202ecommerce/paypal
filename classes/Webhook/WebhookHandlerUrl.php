<?php

/*
 * Since 2007 PayPal
 *
 * NOTICE OF LICENSE
 *
 * This source file is subject to the Academic Free License (AFL 3.0)
 * that is bundled with this package in the file LICENSE.txt.
 * It is also available through the world-wide-web at this URL:
 * http://opensource.org/licenses/afl-3.0.php
 * If you did not receive a copy of the license and are unable to
 * obtain it through the world-wide-web, please send an email
 * to license@prestashop.com so we can send you a copy immediately.
 *
 * DISCLAIMER
 *
 * Do not edit or add to this file if you wish to upgrade PrestaShop to newer
 *  versions in the future. If you wish to customize PrestaShop for your
 *  needs please refer to http://www.prestashop.com for more information.
 *
 *  @author Since 2007 PayPal
 *  @author 202 ecommerce <tech@202-ecommerce.com>
 *  @license http://opensource.org/licenses/osl-3.0.php Open Software License (OSL 3.0)
 *  @copyright PayPal
 *
 */

namespace PaypalAddons\classes\Webhook;

use PaypalAddons\classes\Security\InternalCheckToken;

if (!defined('_PS_VERSION_')) {
    exit;
}

class WebhookHandlerUrl
{
    public function get()
    {
        return $this->build();
    }

    public function getCheckAvailabilityUrl()
    {
        return $this->build(['checkAvailability' => InternalCheckToken::get(InternalCheckToken::SCOPE_WEBHOOK_AVAILABILITY)]);
    }

    /**
     * Builds a URL without friendly URL and language parts: it keeps working
     * when friendly URLs are disabled or languages are deactivated after the webhook was registered
     * (a friendly URL is then served by the home page with a 200, or a language prefix ends in a 404).
     *
     * @param array $params
     *
     * @return string
     */
    protected function build($params = [])
    {
        $query = array_merge(
            [
                'fc' => 'module',
                'module' => 'paypal',
                'controller' => 'webhookhandler',
            ],
            $params
        );
        $url = \Context::getContext()->link->getBaseLink($this->getWebhookShopId(), true) . 'index.php?' . http_build_query($query, '', '&');

        return str_replace('http://', 'https://', $url);
    }

    /**
     * The webhook handler switches to the shop of the order itself,
     * so any shop where the module is enabled can receive the events.
     * The default shop is kept when possible so that the webhook URL does not change.
     *
     * @return int
     */
    protected function getWebhookShopId()
    {
        $idShopDefault = (int) \Configuration::get('PS_SHOP_DEFAULT');

        if (\Shop::isFeatureActive() === false) {
            return $idShopDefault;
        }

        $idModule = (int) \Module::getModuleIdByName('paypal');

        if ($idModule <= 0) {
            return $idShopDefault;
        }

        $query = (new \DbQuery())
            ->select('ms.id_shop')
            ->from('module_shop', 'ms')
            ->innerJoin('shop', 's', 's.id_shop = ms.id_shop')
            ->where('ms.id_module = ' . $idModule)
            ->where('s.active = 1')
            ->where('s.deleted = 0')
            ->orderBy('ms.id_shop = ' . $idShopDefault . ' DESC, ms.id_shop ASC');
        $idShop = (int) \Db::getInstance()->getValue($query);

        return $idShop > 0 ? $idShop : $idShopDefault;
    }
}
