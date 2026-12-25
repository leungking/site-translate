(function () {
  // Plain-JS admin page (no build step, same as js/forum.js): core
  // modules come from flarum.reg, mithril is the global `m`.
  var app = flarum.reg.get('core', 'admin/app');
  var ExtensionPage = flarum.reg.get('core', 'admin/components/ExtensionPage');

  function req(method, url, body) {
    return app.request({ method: method, url: url, body: body });
  }
  function errText(e) {
    return (e && e.response && e.response.errors && e.response.errors[0] && e.response.errors[0].detail)
      || (e && e.message) || '请求失败，请重试。';
  }

  var FIELDS = [
    {
      key: 'deepl_key', type: 'password', label: 'DeepL API Key（备选一）',
      help: 'Google 翻译不可用时先用 DeepL。留空则跳过。Free 版 key 以 :fx 结尾会自动走 api-free 域名。',
      placeholder: 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx:fx'
    },
    {
      key: 'libretranslate_url', type: 'url', label: 'LibreTranslate 地址（备选二）',
      help: '自建 LibreTranslate 的地址，如 https://translate.example.com（不要带 /translate）。留空则跳过。',
      placeholder: 'https://translate.example.com'
    },
    {
      key: 'libretranslate_key', type: 'password', label: 'LibreTranslate API Key（可选）',
      help: '自建实例若开启了 API key 校验才需要填，留空则不发送。',
      placeholder: ''
    },
    {
      key: 'mymemory_email', type: 'email', label: 'MyMemory 联系邮箱（备选三）',
      help: 'MyMemory 无需 key 即可用（匿名约 5,000 字/天）；填邮箱后额度约 50,000 字/天。留空按匿名额度。',
      placeholder: 'you@example.com'
    },
    {
      key: 'protected_terms', type: 'text', label: '不翻译的专名',
      help: '逗号分隔。英文翻译时这些词原样保留，不会被译掉。',
      placeholder: '专名一, 专名二'
    }
  ];

  class SiteTranslateAdminPage extends ExtensionPage {
    constructor() {
      super();
      this.values = {};
      this.loaded = false;
      this.notice = '';
      this.error = '';
      this.busy = false;
    }

    oninit(vnode) {
      super.oninit(vnode);
      req('GET', '/api/hooey/admin/site-translate-settings').then(
        (res) => {
          this.values = (res && res.data) || {};
          this.loaded = true;
          m.redraw();
        },
        (e) => {
          this.error = errText(e);
          this.loaded = true;
          m.redraw();
        }
      );
    }

    save() {
      this.busy = true;
      this.notice = '';
      this.error = '';
      var body = {};
      FIELDS.forEach((f) => { body[f.key] = this.values[f.key] || ''; });
      req('PATCH', '/api/hooey/admin/site-translate-settings', body).then(
        (res) => {
          this.values = (res && res.data) || this.values;
          this.notice = '已保存，立即生效。';
          this.busy = false;
          m.redraw();
        },
        (e) => {
          this.error = errText(e);
          this.busy = false;
          m.redraw();
        }
      );
    }

    content() {
      if (!this.loaded) {
        return m('div.container', [m('h2', '全站翻译'), m('p', '加载中…')]);
      }
      var self = this;
      var groups = FIELDS.map(function (f) {
        return m('div.Form-group', [
          m('label', { style: { display: 'block', marginBottom: '4px' } }, f.label),
          m('p', f.help),
          m('input.FormControl', {
            type: f.type,
            placeholder: f.placeholder,
            autocomplete: 'off',
            value: self.values[f.key] || '',
            oninput: function (e) { self.values[f.key] = e.target.value; }
          })
        ]);
      });
      return m('div.container', [
        m('h2', '全站翻译'),
        m('p', '英文内容先走 Google 翻译（服务器代理，访客不直连 Google）；Google 不可用或被限流时，按下面顺序自动切换备选：DeepL → LibreTranslate → MyMemory。繁體在本机 OpenCC 转换，不出服务器。全部留空也能用（MyMemory 匿名额度兜底）。'),
        this.notice ? m('div.Alert.Alert--success', this.notice) : null,
        this.error ? m('div.Alert.Alert--error', this.error) : null,
        groups,
        m('button.Button.Button--primary', {
          type: 'button',
          disabled: this.busy,
          onclick: function () { self.save(); }
        }, '保存')
      ]);
    }
  }

  app.initializers.add('leungking-site-translate-admin', function () {
    app.registry.for('leungking-site-translate').registerPage(SiteTranslateAdminPage);
  });
})();

module.exports = {};
