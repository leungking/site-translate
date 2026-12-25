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

  // Four engines, each with its own switch, priority (smaller first)
  // and config fields. Defaults: Google + MyMemory on.
  var ENGINES = [
    {
      id: 'google', name: 'Google 翻译',
      help: '服务器代理 Google，访客不直连。非官方端点无公开配额、按服务器 IP 限流。无需配置。',
      fields: []
    },
    {
      id: 'deepl', name: 'DeepL',
      help: '填 API Key 后开启。Free 版 key 以 :fx 结尾会自动走 api-free 域名。',
      fields: [
        { key: 'deepl_key', type: 'password', label: 'DeepL API Key', placeholder: 'xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx:fx' }
      ]
    },
    {
      id: 'libretranslate', name: 'LibreTranslate（自建）',
      help: '填自建实例地址后开启，如 https://translate.example.com（不要带 /translate）。无配额，受主机性能限制。',
      fields: [
        { key: 'libretranslate_url', type: 'url', label: 'LibreTranslate 地址', placeholder: 'https://translate.example.com' },
        { key: 'libretranslate_key', type: 'password', label: 'LibreTranslate API Key（可选）', placeholder: '实例开启 key 校验时才填' }
      ]
    },
    {
      id: 'mymemory', name: 'MyMemory',
      help: '无需 key：匿名约 5,000 字/天，填联系邮箱后约 50,000 字/天。单次请求有长度上限，超长串自动跳过。',
      fields: [
        { key: 'mymemory_email', type: 'email', label: 'MyMemory 联系邮箱（可选）', placeholder: 'you@example.com' }
      ]
    }
  ];
  var ALL_KEYS = ['protected_terms'];
  ENGINES.forEach(function (e) {
    ALL_KEYS.push(e.id + '_enabled', e.id + '_priority');
    e.fields.forEach(function (f) { ALL_KEYS.push(f.key); });
  });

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
      ALL_KEYS.forEach((k) => { body[k] = this.values[k] == null ? '' : String(this.values[k]); });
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

    engineSection(e) {
      var self = this;
      var enabledKey = e.id + '_enabled';
      var priorityKey = e.id + '_priority';
      var children = [
        m('div', { style: { display: 'flex', alignItems: 'center', gap: '16px', flexWrap: 'wrap' } }, [
          m('label', { style: { display: 'flex', alignItems: 'center', gap: '6px', fontWeight: 'bold' } }, [
            m('input', {
              type: 'checkbox',
              checked: String(self.values[enabledKey]) === '1',
              onchange: function (ev) { self.values[enabledKey] = ev.target.checked ? '1' : '0'; }
            }),
            '开启 ' + e.name
          ]),
          m('label', { style: { display: 'flex', alignItems: 'center', gap: '6px' } }, [
            '优先级',
            m('input.FormControl', {
              type: 'number', min: 1, max: 4, step: 1,
              style: { width: '70px' },
              value: self.values[priorityKey] || '',
              oninput: function (ev) { self.values[priorityKey] = ev.target.value; }
            }),
            m('span', '（数字越小越先用，1–4）')
          ])
        ]),
        m('p', e.help)
      ];
      e.fields.forEach(function (f) {
        children.push(m('div.Form-group', [
          m('label', { style: { display: 'block', marginBottom: '4px' } }, f.label),
          m('input.FormControl', {
            type: f.type,
            placeholder: f.placeholder,
            autocomplete: 'off',
            value: self.values[f.key] || '',
            oninput: function (ev) { self.values[f.key] = ev.target.value; }
          })
        ]));
      });
      return m('div.Form-group', {
        style: { border: '1px solid rgba(128,128,128,.35)', borderRadius: '8px', padding: '12px 16px', marginBottom: '16px' }
      }, children);
    }

    content() {
      if (!this.loaded) {
        return m('div.container', [m('h2', '全站翻译'), m('p', '加载中…')]);
      }
      var self = this;
      return m('div.container', [
        m('h2', '全站翻译'),
        m('p', '英文翻译引擎可逐个开启/关闭，并用优先级排序（默认 Google → DeepL → LibreTranslate → MyMemory，默认开启 Google + MyMemory）。排在前面的不可用或被限流时，自动用下一家补齐。繁體在本机 OpenCC 转换，不出服务器。'),
        this.notice ? m('div.Alert.Alert--success', this.notice) : null,
        this.error ? m('div.Alert.Alert--error', this.error) : null,
        ENGINES.map(function (e) { return self.engineSection(e); }),
        m('div.Form-group', [
          m('label', { style: { display: 'block', marginBottom: '4px' } }, '不翻译的专名'),
          m('p', '逗号分隔。英文翻译时这些词原样保留，不会被译掉。'),
          m('input.FormControl', {
            type: 'text',
            placeholder: '专名一, 专名二',
            autocomplete: 'off',
            value: self.values.protected_terms || '',
            oninput: function (ev) { self.values.protected_terms = ev.target.value; }
          })
        ]),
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
