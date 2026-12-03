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
// init incontext
import {Tools} from './tools.js';

const Shortcut = {

  idProduct: null,

  combination: null,

  productQuantity: null,

  page: null,

  button: null,

  controller: sc_init_url,

  controllerScOrder: scOrderUrl,

  styleSetting: typeof styleSetting === 'undefined' ? null : styleSetting,

  isAddAddress: null,

  isMoveButtonAtEnd: null,

  savePaypalAccount: false,

  init() {
    this.updateInfo();
    prestashop.on('updatedProduct', function(e, xhr, settings) {
      Shortcut.checkProductAvailability();
    });
  },

  updateInfo() {
    this.page = $('[data-container-express-checkout]').data('paypal-source-page');
    this.button = document.querySelector('[paypal-button-container]');
    let isAddAddress = document.querySelector('[data-container-express-checkout] [name="isAddAddress"]');
    const vaultCheckbox = document.querySelector('[save-paypal-account]');

    if (this.page == 'product') {
      this.productQuantity = $('input[name="qty"]').val();
      this.idProduct = $('[data-paypal-id-product]').val();
      this.combination = this.getCombination();
    }

    if (isAddAddress) {
      this.isAddAddress = (isAddAddress.value == '1');
    }

    if (vaultCheckbox instanceof HTMLInputElement) {
      this.savePaypalAccount = vaultCheckbox.checked;
    } else {
      this.savePaypalAccount = false;
    }
  },

  getCombination() {
    let combination = [],
      res = false,
      re = /group\[([0-9]+)\]/;

    $.each($('#add-to-cart-or-refresh').serializeArray(), (key, item) => {
      if(res = item.name.match(re)) {
        combination.push(`${res[1]} : ${item.value}`);
      }
    });

    return combination;
  },

  getPaypalButtonsContainer() {
    if (document.querySelector('#paypal-buttons')) {
      return document.querySelector('#paypal-buttons');
    }

    var container = document.createElement('div');
    container.id = 'paypal-buttons';
    container.style = 'width: 300px';

    document.querySelector('#payment-confirmation').after(container);

    return container;
  },

  initButton() {
    if (typeof Shortcut.getStyleSetting()['width'] !== 'undefined') {
      Shortcut.button.style.width = Shortcut.getStyleSetting()['width'] + 'px';
    }

    if (Shortcut.isMoveButtonAtEnd) {
      var paypalButtonsContainer = Shortcut.getPaypalButtonsContainer();
      paypalButtonsContainer.append(Shortcut.button);
      Shortcut.button.style.display = 'none';
    }

    totPaypalSdkButtons.Buttons({
      fundingSource: totPaypalSdkButtons.FUNDING.PAYPAL,

      style: Shortcut.getStyleSetting(),

      createOrder: async function(data, actions) {
        let result = await Shortcut.checkCartStillOrderable();

        if (result) {
          return Shortcut.getIdOrder();
        }
      },

      onError(err) {
        window.location.reload();
      },

      onApprove: function(data, actions) {
        Shortcut.sendData(data);
      },

    }).render(this.button);

    let event = new Event('paypal-after-init-shortcut-button');
    document.dispatchEvent(event);
  },

  sendData(data) {
    let form = document.createElement('form');
    let input = document.createElement('input');

    input.name = "paymentData";
    input.type = "hidden";
    input.value = JSON.stringify(data);

    form.method = "POST";
    form.action = Shortcut.controllerScOrder;

    form.appendChild(input);
    document.body.appendChild(form);
    form.submit();
  },

  getIdOrder() {
    let data = new Object();
    let url = new URL(this.controller);
    url.searchParams.append('ajax', '1');
    url.searchParams.append('action', 'CreateOrder');
    this.updateInfo();
    data['page'] = this.page;
    data['sc'] = true;


    if (this.page == 'product') {
      data['idProduct'] = this.idProduct;
      data['quantity'] = this.productQuantity;
      data['combination'] = this.combination.join('|');
      data['sc'] = true;
    }

    if (this.isAddAddress) {
      data['addAddress'] = true;
    }

    if (this.savePaypalAccount) {
      data['savePaypalAccount'] = true;
    }

    return fetch(url.toString(), {
      method: 'post',
      headers: {
        'content-type': 'application/json;charset=utf-8'
      },
      body: JSON.stringify(data)
    }).then(function(res) {
      return res.json();
    }).then(function(data) {
      if (data.success) {
        return data.idOrder;
      }

      if (data.reason === 'PRODUCTS_UNAVAILABLE') {
        // Cart is no longer orderable: reload so the page shows the current stock state
        window.location.reload();
        throw new Error('Cart contains unavailable products');
      }
    });
  },

  checkProductAvailability() {
    let data = new Object();
    let url = new URL(this.controller);
    url.searchParams.append('ajax', '1');
    url.searchParams.append('action', 'CheckAvailability');
    this.updateInfo();
    data['page'] = this.page;
    data['sc'] = true;

    if (this.page == 'product') {
      data['idProduct'] = this.idProduct;
      data['quantity'] = this.productQuantity;
      data['combination'] = this.combination.join('|');
      data['sc'] = true;
    }

    fetch(url.toString(),
      {
        method: 'post',
        headers: {
          'content-type': 'application/json;charset=utf-8'
        },
        body: JSON.stringify(data),
      }).then(function(res){
        return res.json();
    }).then(function (json) {
      if (json.success) {
        Shortcut.button.style.display = 'block';
      } else {
        Shortcut.button.style.display = 'none';
      }
    });
  },

  getStyleSetting() {
    // Returns a default styles if styleSetting is not setted
    if (this.styleSetting === null) {
      return {
        label: 'buynow',
        height: 35
      };
    }

    return this.styleSetting;
  },

  disableTillConsenting() {
    Tools.disableTillConsenting(
      this.button,
      document.getElementById('conditions_to_approve[terms-and-conditions]')
    );
  },

  hideElementTillPaymentOptionChecked(paymentOptionSelector, hideElementSelector) {
    Tools.hideElementTillPaymentOptionChecked(paymentOptionSelector, hideElementSelector);
  },

  showElementIfPaymentOptionChecked(checkElementSelector, showElementSelector) {
    Tools.showElementIfPaymentOptionChecked(checkElementSelector, showElementSelector);
  },

  addMarkTo(element, styles = {}) {
    if (element instanceof Element == false) {
      return;
    }

    const markContainer = document.createElement('span');

    for (let key in styles) {
      markContainer.style[key] = styles[key];
    }

    markContainer.setAttribute('paypal-mark-container', '');
    element.appendChild(markContainer);

    const mark = totPaypalSdkButtons.Marks({
      fundingSource: totPaypalSdkButtons.FUNDING.PAYPAL
    });

    if (mark.isEligible()) {
      mark.render(markContainer);
    }
  },

  checkCartStillOrderable() {
    let data = new Object();
    let url = new URL(this.controller);
    url.searchParams.append('ajax', '1');
    url.searchParams.append('action', 'CheckAvailability');
    this.updateInfo();
    data['page'] = this.page;
    data['sc'] = true;

    if (this.page == 'product') {
      data['idProduct'] = this.idProduct;
      data['quantity'] = this.productQuantity;
      data['combination'] = this.combination.join('|');
      data['sc'] = true;
    }

    return fetch(url.toString(),
      {
        method: 'post',
        headers: {
          'content-type': 'application/json;charset=utf-8'
        },
        body: JSON.stringify(data),
      }).then(function(res){
        return res.json();
    }).then(function (json) {
      return json.success;
    });
  }

};

window.Shortcut = Shortcut;


