(function () {
  // The forum bundle loads BEFORE the #flarum-json-payload element is
  // parsed, so init must wait for DOMContentLoaded; reading the payload
  // immediately yields {} (no locale, no CSRF token) and every
  // /api/site-translate POST then fails CSRF validation (400).
  function init() {
  if (document.getElementById('site-translate-switch')) return;
  var LANGS = [
    { id: 'zh', label: '简' },
    { id: 'zh-TW', label: '繁' },
    { id: 'en', label: 'EN' }
  ];
  // One language entry for the whole site: this pill drives both the
  // Flarum interface locale (zh-Hans / zh-Hant / en) and content
  // translation. The header locale dropdown is disabled in settings
  // (show_language_selector=0).
  var LOCALES = { 'zh': 'zh-Hans', 'zh-TW': 'zh-Hant', 'en': 'en' };
  function readPayload() {
    try {
      return JSON.parse(document.getElementById('flarum-json-payload').textContent) || {};
    } catch (e) { return {}; }
  }
  var payload = readPayload();
  // Always read the CSRF token fresh at request time.
  function csrfToken() {
    return (readPayload().session || {}).csrfToken || (payload.session || {}).csrfToken || '';
  }
  var pageLocale = payload.locale || 'zh-Hans';
  var stored = localStorage.getItem('site-translate-lang');
  var current;
  if (stored && LOCALES[stored]) {
    current = stored;
  } else {
    // First visit (or locale set elsewhere before): follow the
    // interface locale the server rendered with.
    current = pageLocale === 'en' ? 'en' : (pageLocale === 'zh-Hant' ? 'zh-TW' : 'zh');
    localStorage.setItem('site-translate-lang', current);
  }

  function syncLocale(lang, done) {
    var target = LOCALES[lang];
    // Guests: core reads the locale cookie. Logged-in users: core
    // reads the saved preference, so persist it too (best effort).
    document.cookie = 'locale=' + target + '; path=/; max-age=31536000; SameSite=Lax';
    var session = readPayload().session || {};
    if (!session.userId) { done(); return; }
    var finished = false;
    var finish = function () { if (!finished) { finished = true; done(); } };
    setTimeout(finish, 1500);
    fetch('/api/users/' + session.userId, {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': session.csrfToken || '' },
      body: JSON.stringify({ data: { type: 'users', id: String(session.userId),
        attributes: { preferences: { locale: target } } } })
    }).then(finish).catch(finish);
  }

  function reloadKeepingScroll() {
    try { sessionStorage.setItem('site-translate-scroll', String(window.scrollY)); } catch (e) {}
    location.reload();
  }
  var originals = new WeakMap();
  var appliedLang = new WeakMap();
  var translating = false;
  var SKIP_TAGS = { SCRIPT: 1, STYLE: 1, CODE: 1, PRE: 1, TEXTAREA: 1, INPUT: 1, SELECT: 1, OPTION: 1, NOSCRIPT: 1 };
  // Private pages are never sent to any translation API: settings,
  // notifications, private messages/dialogs. Plugin pages below
  // (my houses, mortgage, repairs, complaint) use the local
  // dictionary only for EN, so their private values never leave
  // the browser either; 繁體 there is local OpenCC on our server.
  var SKIP_PATHS = [/^\/settings/, /^\/admin/, /^\/notifications/, /^\/messages\b/, /^\/dialogs\b/];
  var PLUGIN_PATHS = [/^\/my-houses/, /^\/mortgage/, /^\/repairs?\b/, /^\/elections\b/, /^\/complaint\b/, /^\/travel\b/];
  function pluginPage() {
    return PLUGIN_PATHS.some(function (re) { return re.test(location.pathname); });
  }
  // Local dictionary for self-built plugin pages (my houses, mortgage,
  // repair, election). Fixed UI wording only: dynamic values (flat
  // numbers, amounts, areas, dates, nicknames) are never sent to any
  // translation API. Longest keys first so composite strings win.
  var DICT_EN = {
    '预警': 'Warnings',
    '气象预警': 'Weather warning',
    '台风': 'Typhoon',
    '地震': 'Earthquake',
    '中心距此约': 'centre about ',
    '距此约': 'about ',
    '公里': 'km',
    '最大风速': 'max wind ',
    '米/秒': 'm/s',
    '中央气象台台风网': 'CMA Typhoon',
    '中央气象台': 'CMA',
    '便民信息': 'Community Info',
    '空气质量': 'Air quality',
    '室外体感': 'Outdoor feels like',
    '穿衣：': 'Wear: ',
    '羽绒服+帽子围巾': 'down jacket, hat and scarf',
    '羽绒服': 'down jacket',
    '厚外套': 'thick coat',
    '外套+长裤': 'jacket and trousers',
    '薄外套': 'light jacket',
    '长袖': 'long sleeves',
    '短袖透气+防晒': 'breathable short sleeves, sunscreen',
    '短袖': 'short sleeves',
    '带伞': 'take an umbrella',
    '空气': 'Air',
    '房贷利率': 'Mortgage rates',
    '房贷计算器': 'Mortgage calculator',
    '公积金贷款': 'Housing-fund loan',
    '公积金贷款利率': 'Housing-fund rate',
    '商业贷款': 'Commercial loan',
    '首套': 'First home',
    '二套': 'Second home',
    '入学教育': 'School admission',
    '出行': 'Travel',
    '深圳教育局': 'Shenzhen Education Bureau',
    '深圳市教育局': 'Shenzhen Education Bureau',
    '教育局': 'Education Bureau',
    '深圳交警': 'Shenzhen Traffic Police',
    '深圳地铁': 'Shenzhen Metro',
    '宝安教育入学': 'Baoan school admission',
    '深圳卫健委': 'Shenzhen Health Commission',
    '深圳住建局': 'Shenzhen Housing Bureau',
    '深圳市卫生健康委员会': 'Shenzhen Health Commission',
    '深圳市住房和建设局': 'Shenzhen Housing Bureau',
    '深圳市住房和建设局住房公积金专题': 'Shenzhen Housing Bureau housing-fund page',
    '深圳市住房公积金管理中心': 'Shenzhen Housing Fund Center',
    '住房公积金': 'Housing fund',
    '深圳市医疗保障局': 'Shenzhen Healthcare Security Bureau',
    '深圳市人力资源和社会保障局': 'Shenzhen HR and Social Security Bureau',
    '卫健委': 'Health Commission',
    '住建局': 'Housing Bureau',
    '医保局': 'Healthcare Security',
    '人社局': 'HR Bureau',
    '停水 / 停电 / 燃气 / 预警': 'Water / Power / Gas / Warnings',
    '停水查询': 'Water outage',
    '停电查询': 'Power outage',
    '停气查询': 'Gas outage',
    '气象预警': 'Weather warnings',
    '暂无': 'None',
    '今天': 'Today',
    '明天': 'Tomorrow',
    '降雨概率': 'Rain chance',
    '最大风': 'Max wind',
    '体感': 'Feels like',
    '湿度': 'Humidity',
    '降雨': 'Rain',
    '天气': 'Weather',
    '晴间多云': 'Mostly sunny',
    '多云': 'Cloudy',
    '阴': 'Overcast',
    '晴': 'Sunny',
    '雾': 'Fog',
    '毛毛雨': 'Drizzle',
    '小雨': 'Light rain',
    '中雨': 'Rain',
    '大雨': 'Heavy rain',
    '阵雨': 'Showers',
    '暴雨': 'Storm rain',
    '雷阵雨': 'Thunderstorms',
    '加载失败': 'Load failed',
    '大陆侧「i口岸」': 'Mainland side "i口岸"',
    '长按识别': 'Long-press to open',
    '复制「i口岸」并打开微信': 'Copy "i口岸" and open WeChat',
    '香港侧排队': 'Hong Kong side queues',
    '数据来源：香港入境事务处': 'Source: Hong Kong Immigration Department',
    '路线查询未开通': 'Route planning not enabled',
    '没查到路线': 'No route found',
    '口岸数据取不到': 'Border data unavailable',
    '查询太频繁': 'Too many queries',
    '查询失败': 'Query failed',
    '目的地': 'Destination',
    '已收车 · 明日首班': 'Service ended · First train tomorrow',
    '计划时刻': 'Scheduled',
    '已复制': 'Copied',
    '地铁公交路线': 'Metro and bus route',
    '铁路与航班': 'Rail and flights',
    '入境香港：畅顺 <30分钟': 'Entering Hong Kong: Normal <30 min',
    '入境香港：繁忙 <45分钟': 'Entering Hong Kong: Busy <45 min',
    '入境香港：非常繁忙 ≥45分钟': 'Entering Hong Kong: Very busy ≥45 min',
    '出境香港：畅顺 <30分钟': 'Leaving Hong Kong: Normal <30 min',
    '出境香港：繁忙 <45分钟': 'Leaving Hong Kong: Busy <45 min',
    '出境香港：非常繁忙 ≥45分钟': 'Leaving Hong Kong: Very busy ≥45 min',
    '入境香港：非服务时间': 'Entering Hong Kong: Non-service hours',
    '出境香港：非服务时间': 'Leaving Hong Kong: Non-service hours',
    '福田（落马洲支线）': 'Futian (Lok Ma Chau Spur Line)',
    '莲塘（香园围）': 'Liantang (Heung Yuen Wai)',
    '港珠澳大桥': 'Hong Kong-Zhuhai-Macao Bridge',
    '深圳湾口岸': 'Shenzhen Bay Port',
    '出行助手': 'Travel Assistant',
    '路线规划': 'Route Planning',
    '口岸通关': 'Border Crossing',
    '即将发车': 'Departing now',
    '分钟后': ' min later',
    '首班': 'First train',
    '末班': 'Last train',
    '当前约每': 'about every',
    '分钟一班': 'min',
    '出发：': 'From: ',
    '机场': 'Airport',
    '前海': 'Qianhai',
    '福田': 'Futian',
    '深圳北': 'Shenzhen North',
    '罗湖': 'Luohu',
    '深圳湾': 'Shenzhen Bay',
    '皇岗': 'Huanggang',
    '莲塘': 'Liantang',
    '落马洲': 'Lok Ma Chau',
    '文锦渡': 'Man Kam To',
    '沙头角': 'Sha Tau Kok',
    '查询中…': 'Searching…',
    '数据来源：': 'Source: ',
    '更新：': 'Updated: ',
    '加载中…': 'Loading…',
    '换乘': 'Transfers',
    '步行': 'Walk',
    '分钟': 'min',
    '公里': 'km',
    '开放': 'Open',
    '查询': 'Search',
    '，补充地址填所选楼栋单元。微信小程序无法从网页直达：复制小程序名后打开微信，搜索粘贴即可进入；也可拨打12345口述。': ', and the supplementary address is the selected building and unit. The WeChat applet cannot be opened directly from the web: copy the applet name, open WeChat, search and paste to enter; or call 12345 to dictate.',
    '请主管部门督促物业及维保单位公开故障原因、维保复检及救援记录，全面排查': 'Please urge property management and the maintenance company to disclose the fault cause, maintenance re-inspection and rescue records, and fully inspect ',
    '全部电梯并公示整改结果。': ' all elevators and publish the rectification results.',
    '请主管部门督促物业核实处理并书面答复，公示整改结果。': 'Please urge property management to verify, handle and reply in writing, and publish the rectification results.',
    '请主管部门核实装修报备要求并督促相关单位明确答复、规范办理。': 'Please verify the renovation filing requirements and urge the relevant units to reply clearly and handle them properly.',
    '请主管部门督促物业公示停车收费依据与管理规则，规范停车管理。': 'Please urge property management to publish the parking fee basis and management rules, and standardize parking management.',
    '请主管部门核实噪音来源，督促责任方整改并答复处理结果。': 'Please verify the noise source, urge the responsible party to rectify it, and reply with the result.',
    '请主管部门核实处理并答复处理结果。': 'Please verify, handle and reply with the result.',
    '复制「@深圳-民意速办」并打开微信': 'Copy "@深圳-民意速办" and open WeChat',
    '已复制，去民意速办粘贴提交。': 'Copied; paste it in 民意速办 to submit.',
    '回填工单号需先登录论坛。': 'Please log in to the forum to file a ticket number.',
    '这个工单号已回填过。': 'This ticket number has already been filed.',
    '回填失败，请检查工单号。': 'Filing failed; please check the ticket number.',
    '回填失败，请重试。': 'Filing failed; please try again.',
    '已回填，谢谢。': 'Filed, thank you.',
    '发生了什么、后果、物业答复': 'What happened, the consequences, property management reply',
    '（请补充具体情况）': '(please add details)',
    '生成的投诉文本': 'Generated complaint text',
    '已回填工单共': 'Tickets filed: ',
    '事发地址填': 'Incident address: ',
    '投诉助手': 'Complaint Assistant',
    '问题类型': 'Question type',
    '电梯故障': 'Elevator fault',
    '装修报备': 'Renovation filing',
    '停车': 'Parking',
    '噪音': 'Noise',
    '选择楼栋': 'Select building',
    '选择单元': 'Select unit',
    '不填房号': 'No room number',
    '房号（可选）': 'Room number (optional)',
    '发生日期': 'Occurrence date',
    '简述': 'Brief description',
    '一键复制': 'One-click copy',
    '提交入口': 'Submit entry',
    '打开微信': 'Open WeChat',
    '拨打12345': 'Call 12345',
    '工单号': 'Ticket number',
    '回填工单号': 'File ticket number',
    '楼栋': 'building',
    '单元': 'unit',
    '业主，反映': ', reporting a ',
    '问题。': ' issue. ',
    '我是': 'I am an owner at ',
    '登录并完成房屋认证后可见。仅本人可见。': 'Visible after login and home verification. Only you can see this.',
    '你还没有已认证房屋。完成认证后可见房屋信息与贷款方案。仅本人可见。': 'No verified home yet. Verify to see home details and loan plans. Only you can see this.',
    '设置昵称': 'Set nickname',
    '结果仅供参考，以银行/公积金中心审批为准。': 'For reference only; subject to bank/provident-fund approval.',
    '可贷额度取三者最小值。测算仅供参考。': 'Eligible amount is the lowest of the three. For reference only.',
    '联系方式、预约时间、房号只给物业，不公开。': 'Contact details, appointment time and flat number go to property management only, not published.',
    '你还没有认证房屋。维修申报需先完成房屋认证；如为租户或代报，请联系物业或业委会。': 'You have not verified a home yet. Repair requests require home verification first; tenants or those reporting for others, please contact property management or the owners committee.',
    '认证住户可提名认证住户（自荐或推荐他人），无需管理员审核。': 'Verified residents may nominate verified residents (self or others) without admin review.',
    '认证房屋有误时，在这里申请纠正到正确房屋，管理员审核通过后生效。': 'If your verified home is wrong, apply here to correct it. It takes effect after admin approval.',
    '房屋（须与邀请码绑定的房屋一致，可搜索选择）': 'Home (must match the invite code; search to select)',
    '在帖内显示栋/单元（不显示房号；房号只留给物业）': 'Show building/unit in the post (flat number hidden; only property management sees it)',
    '当前认证房屋（可选，审核通过后将移除该认证）': 'Current verified home (optional; removed after approval)',
    '确定删除该贷款方案吗？相关的提前还款、商转公与利率记录会一并删除。': 'Delete this loan plan? Related early-repayment, conversion and rate records will also be deleted.',
    '确定开始投票吗？投票帖将生成，候选人名单随即锁定。': 'Start voting? The voting post will be created and the candidate list locked.',
    '确定结束提名、进入公示期吗？': 'End nominations and enter the publicity period?',
    '确定公布结果吗？公布后将同步业委会成员组。': 'Publish the results? The owners committee group will be synced.',
    '确定移除该候选人吗？移除记录会保留公示。': 'Remove this candidate? The removal record stays public.',
    '组合贷的公积金金额须大于 0 且小于贷款总额，商贷金额自动配平。': 'The provident-fund part must be above 0 and below the total loan; the commercial part balances automatically.',
    '提前还款期数须在第 1 期之后、最后一期之前。': 'Early repayment must fall after period 1 and before the last period.',
    '首付不能为负数（贷款总额已超过房屋总价）。': 'Down payment cannot be negative (loan exceeds the home price).',
    '生效日期（将吸附到该日期后的首个还款日）': 'Effective date (snaps to the next repayment day)',
    '预约上门时间（可选，只留给物业）': 'Visit time (optional, property management only)',
    '公示截止（仅展示，可空）': 'Publicity ends (display only, optional)',
    '提名截止（仅展示，可空）': 'Nominations end (display only, optional)',
    '公积金贷款额（元，不填默认 70 万封顶）': 'Provident-fund loan (CNY; blank = 700k cap)',
    '如 首套房贷（不填则为“房贷方案”）': 'e.g. First-home loan (blank = "Loan plan")',
    '如：注册时选错单元，实际为…': 'e.g. Wrong unit chosen at registration; actually…',
    '搜索小区/楼栋/房号，如 41栋、1002': 'Search building/flat, e.g. 41栋, 1002',
    '全部维修单（物业 / 管理员视角）': 'All repair requests (property / admin view)',
    '请填写纠错原因（至少 5 字）。': 'Please give a reason (at least 5 characters).',
    '请先搜索并选择要纠正到的房屋。': 'Please search and select the correct home first.',
    '组合贷先还利率较高的商贷部分': 'Combination loans repay the higher-rate commercial part first',
    '纠错申请已提交，等待管理员审核。': 'Correction submitted, awaiting admin review.',
    '投票帖已生成，进入投票期。': 'Voting post created; voting has started.',
    '候选人已移除（记录保留）。': 'Candidate removed (record kept).',
    '改状态失败，请检查权限后重试。': 'Status change failed; check permissions and retry.',
    '提交失败，请检查权限后重试。': 'Submit failed; check permissions and retry.',
    '加载失败，请刷新重试。': 'Load failed; refresh and retry.',
    '请求失败，请稍后再试。': 'Request failed; try again later.',
    '年利率须在 0–20% 之间。': 'Rate must be between 0–20%.',
    '期限须在 1–684 个月之间。': 'Term must be 1–684 months.',
    '提前还款金额须大于 0。': 'Early repayment amount must be above 0.',
    '贷款总额须大于 0。': 'Total loan must be above 0.',
    '首付须小于房屋总价。': 'Down payment must be below the home price.',
    '请填写房屋总价。': 'Please enter the home price.',
    '请填写标题与投票截止时间。': 'Please enter a title and voting deadline.',
    '请填写标题和维修内容。': 'Please enter a title and repair details.',
    '请先登录后查看。': 'Please log in to view.',
    '请先登录后申报维修。': 'Please log in to request a repair.',
    '请登录后查看。': 'Please log in to view.',
    '请描述故障情况、位置等': 'Describe the fault, location, etc.',
    '例如：厨房水管漏水': 'e.g. Kitchen pipe leak',
    '搜索被提名人（用户名或昵称）': 'Search nominee (username or nickname)',
    '输入用户名或昵称搜索': 'Search by username or nickname',
    '要纠正到的房屋（搜索选择）': 'Correct home (search to select)',
    '填写公示牌（管理员或业委会成员）': 'Edit notice board (admin or committee)',
    '预填 3.05%，请按贷款合同修改': 'Pre-filled 3.05%; adjust to your contract',
    '参考利率：LPR 5年期': 'Reference: 5-year LPR',
    '购房总价（元，可不填）': 'Home price (CNY, optional)',
    '贷款期限（月，最长 684）': 'Loan term (months, max 684)',
    '提前还款金额（元）': 'Early repayment (CNY)',
    '公积金贷款额（元）': 'Provident-fund loan (CNY)',
    '公积金年利率（%）': 'Provident-fund rate (%/yr)',
    '商贷年利率（%）': 'Commercial rate (%/yr)',
    '转后公积金年利率（%）': 'New provident-fund rate (%/yr)',
    '房屋总价（万元）': 'Home price (10k CNY)',
    '房屋总价（元）': 'Home price (CNY)',
    '贷款总额（元）': 'Total loan (CNY)',
    '首付金额（元）': 'Down payment (CNY)',
    '首付比例（%）': 'Down payment (%)',
    '新利率（%）': 'New rate (%/yr)',
    '联系方式（只留给物业）': 'Contact (property management only)',
    '自定义期限（月）': 'Custom term (months)',
    '在第几期还款后': 'After which period',
    '提前还款方式': 'Early repayment method',
    '减少月供（期限不变）': 'Lower payment (same term)',
    '缩短期限（月供不变）': 'Shorten term (same payment)',
    '展开还款计划表': 'Show repayment schedule',
    '收起还款计划表': 'Hide repayment schedule',
    '再显示 60 期': 'Show 60 more periods',
    '已显示': 'shown',
    '购房总支出（首付+贷款本息）': 'Total outlay (down payment + principal & interest)',
    '贷款还款总额（本息）': 'Total repayment (principal & interest)',
    '贷款总利息': 'Total interest',
    '房屋总价': 'Home price',
    '每月月供': 'Monthly payment',
    '首月月供': 'First monthly payment',
    '下次还款': 'Next repayment',
    '每月递减': 'decreases monthly by',
    '月递减': 'monthly decrease',
    '提前还款后月供见计划表第': 'payment after early repayment: see schedule period',
    '期数': 'periods',
    '票': 'votes',
    '户参与': 'households took part',
    '参与情况': 'Turnout',
    '全部候选人得票': 'All candidate votes',
    '当选名单': 'Elected',
    '得票': 'Votes',
    '提名人': 'Nominator',
    '提名于': 'nominated',
    '申报时间': 'Reported',
    '联系方式': 'Contact',
    '预约上门': 'Visit',
    '类别': 'Category',
    '紧急程度': 'Urgency',
    '状态': 'Status',
    '席位': 'Seats',
    '审核备注': 'Review note',
    '认证来源': 'Verification source',
    '来源：我的房屋': 'Source: My Home',
    '组合分配：商贷': 'Split: commercial',
    '公积金': 'Provident fund',
    '商贷': 'Commercial',
    '总利息': 'Total interest',
    '年利率': 'rate',
    '含提前还款': 'incl. early repayment',
    '天内到期': 'days to expiry',
    '今天到期': 'expires today',
    '改贷款额会自动反推首付': 'editing the loan recalculates the down payment',
    '万元': '×10k CNY',
    '个月': 'months',
    '回复': 'replies',
    '我的房屋': 'My Home',
    '房贷计算': 'Mortgage Calculator',
    '销售总价': 'Total price',
    '单价': 'Unit price',
    '预测绘面积': 'Surveyed area',
    '套内面积': 'Interior area',
    '分摊面积': 'Shared area',
    '房屋状态': 'Home status',
    '可认证': 'Verifiable',
    '认证状态': 'Verification',
    '已认证': 'Verified',
    '未认证': 'Unverified',
    '认证时间': 'Verified on',
    '贷款方案': 'Loan plans',
    '房贷方案': 'Loan plan',
    '纯公积金': 'Provident fund only',
    '纯商业贷款': 'Commercial only',
    '组合贷': 'Combination loan',
    '公积金贷款': 'Provident-fund loan',
    '商业贷款': 'Commercial loan',
    '等额本息': 'Equal payment',
    '等额本金': 'Equal principal',
    '详情': 'Details',
    '编辑': 'Edit',
    '删除': 'Delete',
    '新增贷款方案': 'New loan plan',
    '新建贷款方案': 'New loan plan',
    '编辑贷款方案': 'Edit loan plan',
    '保存方案': 'Save plan',
    '方案名称': 'Plan name',
    '方案详情': 'Plan details',
    '方案已保存。': 'Plan saved.',
    '方案已创建。': 'Plan created.',
    '方案已删除。': 'Plan deleted.',
    '已删除。': 'Deleted.',
    '认证纠错': 'Correct verification',
    '我的纠错申请': 'My correction requests',
    '纠错原因': 'Reason',
    '提交纠错申请': 'Submit correction',
    '暂无已认证房屋。': 'No verified home yet.',
    '查看我的房屋': 'View My Home',
    '业主': 'Owner',
    '家属': 'Family',
    '租户': 'Tenant',
    '业主码': 'Owner code',
    '住户码': 'Resident code',
    '商家码': 'Merchant code',
    '公务码': 'Official code',
    '邀请码': 'Invite code',
    '房屋': 'Home',
    '搜索房屋': 'Search homes',
    '已选：': 'Selected: ',
    '搜索': 'Search',
    '两房': '2-bed',
    '三房': '3-bed',
    '贷款类型': 'Loan type',
    '贷款方式': 'Loan method',
    '还款方式': 'Repayment method',
    '贷款期限': 'Loan term',
    '自定义月数': 'Custom months',
    '计算结果': 'Result',
    '月供': 'Monthly payment',
    '公积金月供': 'Provident-fund payment',
    '商贷月供': 'Commercial payment',
    '本金': 'Principal',
    '利息': 'Interest',
    '剩余本金': 'Remaining principal',
    '还款日': 'Repayment day',
    '首次还款日': 'First repayment date',
    '提前还款': 'Early repayment',
    '提前还款试算': 'Early repayment trial',
    '试算提前还款': 'Try early repayment',
    '添加提前还款': 'Add early repayment',
    '暂无提前还款记录。': 'No early repayment records.',
    '减少月供': 'Lower payment',
    '缩短年限': 'Shorten term',
    '商转公试算': 'Commercial-to-provident trial',
    '添加商转公': 'Add conversion',
    '暂无商转公记录。': 'No conversion records.',
    '转贷日期（未来还款日）': 'Conversion date (future repayment day)',
    '利率历史': 'Rate history',
    '添加利率变动': 'Add rate change',
    '生效日期': 'Effective date',
    '首套预填，可改': 'First-home pre-fill, editable',
    '维修申报': 'Repair request',
    '维修列表': 'Repair list',
    '我的维修单': 'My repair requests',
    '维修类别': 'Category',
    '维修内容': 'Details',
    '维修状态': 'Status',
    '提交维修申报': 'Submit repair request',
    '暂无维修单。': 'No repair requests.',
    '标题': 'Title',
    '手机号或微信': 'Mobile or WeChat',
    '水电': 'Plumbing & electrical',
    '墙面地面': 'Walls & floors',
    '门窗锁具': 'Doors, windows & locks',
    '电梯': 'Elevator',
    '公共设施': 'Public facilities',
    '其他': 'Other',
    '一般': 'Normal',
    '不紧急': 'Not urgent',
    '紧急': 'Urgent',
    '非常紧急': 'Very urgent',
    '待处理': 'Pending',
    '处理中': 'In progress',
    '已完成': 'Done',
    '已通过': 'Approved',
    '已驳回': 'Rejected',
    '待审核': 'Awaiting review',
    '显示全部': 'Show all',
    '搜索标题关键词': 'Search title keywords',
    '下一页': 'Next page',
    '业委会选举': 'Owners Committee Election',
    '选举': 'Election',
    '新建选举': 'New election',
    '收起新建选举': 'Hide new election',
    '创建选举': 'Create election',
    '创建中…': 'Creating…',
    '选举不存在。': 'Election not found.',
    '暂无选举。': 'No elections.',
    '← 选举列表': '← Elections',
    '席位数': 'Seats',
    '投票截止时间': 'Voting deadline',
    '提名截止（展示）': 'Nominations end',
    '公示截止（展示）': 'Publicity ends',
    '投票截止': 'Voting ends',
    '提名中': 'Nominating',
    '公示中': 'Publicity',
    '投票中': 'Voting',
    '已结束': 'Ended',
    '结果公示': 'Results',
    '候选人': 'Candidate',
    '暂无提名。': 'No nominations.',
    '提名候选人': 'Nominate',
    '提交提名': 'Submit nomination',
    '已移除': 'Removed',
    '移除候选人': 'Remove candidate',
    '已添加。': 'Added.',
    '公示牌': 'Notice board',
    '保存公示牌': 'Save notice board',
    '公示牌已保存。': 'Notice board saved.',
    '公示牌暂无内容。': 'Notice board is empty.',
    '推进到公示': 'Move to publicity',
    '已推进到公示期。': 'Moved to publicity period.',
    '开始投票': 'Start voting',
    '公布结果': 'Publish results',
    '结果已公示。': 'Results published.',
    '前往投票帖': 'Go to voting post',
    '投票': 'Vote',
    '物业服务': 'Property service',
    '保存中…': 'Saving…',
    '公示中…': 'Publishing…',
    '推进中…': 'Moving…',
    '生成中…': 'Generating…',
    '提交中…': 'Submitting…',
    '添加中…': 'Adding…',
    '加载中…': 'Loading…',
    '收起详情': 'Hide details',
    '查看详情': 'View details',
    '取消': 'Cancel',
    '确定': 'Confirm',
    '— 已经到底啦 —': "— That's all —",
    '已经到底啦': "That's all",
    '回到顶部': 'Back to top',
    '共 ': 'Total ',
    ' 期）': ' periods)',
    ' 期': ' periods',
    '（第 ': '(No. ',
    '，至 ': ', to ',
    '约 ': 'approx. ',
    '年（': 'yrs (',
    ' 页': ' page',
    ' 起 ·': ' from ·',
    '名：': 'place: ',
    '条，第 ': 'items, page '
  };
  var DICT_KEYS = Object.keys(DICT_EN).sort(function (a, b) { return b.length - a.length; });
  function dictTranslate(text) {
    var out = text;
    for (var i = 0; i < DICT_KEYS.length; i++) {
      var k = DICT_KEYS[i];
      if (out.indexOf(k) !== -1) out = out.split(k).join(DICT_EN[k]);
    }
    return out;
  }


  function skipPage() {
    return SKIP_PATHS.some(function (re) { return re.test(location.pathname); });
  }


  // Font size: standard / large / xlarge, persisted, whole site.
  // Chosen after comparing three approaches on the real forum.css:
  //  - root rem: only 11 of 245 font-size rules use rem (173 use px),
  //    so almost nothing would grow.
  //  - body zoom: uniform, but also scales images, spacing and fixed
  //    bars, and shrinks the effective mobile viewport (390 -> 312px
  //    at 1.25), crowding nav and lists.
  //  - generated per-selector overrides (this): walk every same-origin
  //    stylesheet, re-emit each px font-size rule scaled by the factor
  //    under html[data-font-size], preserving @media. Real font-size
  //    change, layout/images/spacing untouched, no leftover small text.
  //    rem/em/% rules grow via root/body size, post text via
  //    --post-font-size, and inline-styled plugin text via a scan.
  var FONT_SIZES = [
    { id: 'standard', label: '标准', factor: 1 },
    { id: 'large', label: '大', factor: 1.12 },
    { id: 'xlarge', label: '特大', factor: 1.25 }
  ];
  var fontSize = localStorage.getItem('site-font-size');
  if (!FONT_SIZES.some(function (f) { return f.id === fontSize; })) fontSize = 'standard';
  var fontStyle = document.createElement('style');
  fontStyle.id = 'site-font-size-style';
  document.head.appendChild(fontStyle);
  function fontFactor(id) {
    var f = FONT_SIZES.filter(function (x) { return x.id === id; })[0];
    return f ? f.factor : 1;
  }
  function buildFontCss(id) {
    var factor = fontFactor(id);
    if (factor === 1) return '#site-translate-switch{font-size:13px!important}';
    var prefix = 'html[data-font-size="' + id + '"] ';
    var out = [
      prefix.trim() + '{font-size:' + (factor * 100) + '%}',
      prefix + 'body{font-size:' + (13 * factor).toFixed(2) + 'px}',
      prefix.trim() + '{--post-font-size:' + (14 * factor).toFixed(2) + 'px}',
      '@media (min-width:1100px){' + prefix.trim() + '{--post-font-size:' + (15 * factor).toFixed(2) + 'px}}',
      // Marquee bar has a fixed height; grow its text less so it
      // never clips or pushes content.
      prefix + '.ci-bar{font-size:' + (13 * Math.min(factor, 1.15)).toFixed(2) + 'px;line-height:1.35}',
      '#site-translate-switch{font-size:13px!important}'
    ];
    function walk(rules, media) {
      for (var i = 0; i < rules.length; i++) {
        var r = rules[i];
        if (r.type === 4) { walk(r.cssRules, r.conditionText); continue; }
        if (!r.selectorText || !r.style) continue;
        var v = r.style.getPropertyValue('font-size');
        var m = v && v.match(/^([\d.]+)px$/);
        if (!m) continue;
        if (r.selectorText.indexOf('#site-translate-switch') !== -1) continue;
        if (r.selectorText.indexOf('.ci-bar') !== -1) continue;
        var sels = r.selectorText.split(',').map(function (s) { return prefix + s.trim(); }).join(',');
        var rule = sels + '{font-size:' + (parseFloat(m[1]) * factor).toFixed(2) + 'px!important}';
        out.push(media ? '@media ' + media + '{' + rule + '}' : rule);
      }
    }
    for (var i = 0; i < document.styleSheets.length; i++) {
      var sh = document.styleSheets[i];
      if (sh.ownerNode === fontStyle) continue;
      try { walk(sh.cssRules, null); } catch (e) { /* cross-origin sheet: skip */ }
    }
    return out.join('\n');
  }
  // Inline-styled text (plugin cards, marquee segments): scale from
  // the remembered original so switching sizes never compounds.
  function scaleInline(root) {
    var factor = fontFactor(fontSize);
    var els = [];
    if (root.nodeType === 1) els.push(root);
    if (root.querySelectorAll) root.querySelectorAll('[style]').forEach(function (el) { els.push(el); });
    els.forEach(function (el) {
      if (!el.style || el.closest('#site-translate-switch, .ci-bar')) return;
      var orig = el.getAttribute('data-fs-orig');
      if (orig === null) {
        var m = (el.style.fontSize || '').match(/^([\d.]+)px$/);
        if (!m) return;
        orig = m[1];
        el.setAttribute('data-fs-orig', orig);
      }
      var want = factor === 1 ? orig + 'px' : (parseFloat(orig) * factor).toFixed(2) + 'px';
      if (el.style.fontSize !== want) el.style.fontSize = want;
    });
  }
  var fontRebuildTimer = null;
  function refreshFontCss() {
    fontStyle.textContent = buildFontCss(fontSize);
    scaleInline(document.body);
  }
  function applyFontSize(id) {
    fontSize = id;
    localStorage.setItem('site-font-size', id);
    document.documentElement.setAttribute('data-font-size', id);
    refreshFontCss();
    if (typeof box !== 'undefined' && box) box.querySelectorAll('button[data-font]').forEach(function (b) {
      var on = b.getAttribute('data-font') === id;
      b.classList.toggle('is-current', on);
      b.style.background = on ? 'var(--primary-color,#0f766e)' : 'transparent';
      b.style.color = on ? '#fff' : '';
      b.style.fontWeight = on ? '700' : '400';
    });
  }
  document.documentElement.setAttribute('data-font-size', fontSize);
  // Plugin stylesheets are injected after load; regenerate when the
  // head gains a style/link so their text is covered too. New DOM
  // (route changes, marquee, cards) gets its inline text scaled.
  new MutationObserver(function (muts) {
    var headChanged = muts.some(function (m) { return m.target === document.head; });
    if (headChanged && fontSize !== 'standard') {
      clearTimeout(fontRebuildTimer);
      fontRebuildTimer = setTimeout(refreshFontCss, 50);
    }
    if (fontSize !== 'standard') muts.forEach(function (m) {
      m.addedNodes.forEach(function (n) { if (n.nodeType === 1 && n !== fontStyle) scaleInline(n); });
    });
  }).observe(document.documentElement, { childList: true, subtree: true });

  // Switcher: collapsed to a single round button showing only the
  // current language (简 / 繁 / EN) on every device. Tap to expand
  // the three options; picking one collapses and switches. Auto-
  // collapses after a few idle seconds or on outside tap.
  var box = document.createElement('div');
  box.id = 'site-translate-switch';
  box.className = 'is-collapsed';
  box.setAttribute('style', 'position:fixed;right:14px;bottom:84px;z-index:1040;display:flex;flex-direction:column;gap:2px;align-items:stretch;background:var(--body-bg,#fff);border:1px solid color-mix(in srgb, var(--primary-color,#0f766e) 55%, var(--text-color,#111));border-radius:18px;padding:3px;box-shadow:0 2px 10px rgba(0,0,0,.18);font-size:13px;line-height:1');
  var collapseTimer = null;
  function collapse() {
    box.classList.add('is-collapsed');
    if (collapseTimer) { clearTimeout(collapseTimer); collapseTimer = null; }
  }
  function expand() {
    box.classList.remove('is-collapsed');
    if (collapseTimer) clearTimeout(collapseTimer);
    collapseTimer = setTimeout(collapse, 6000);
  }
  var langRow = document.createElement('div');
  langRow.setAttribute('style', 'display:flex;gap:2px;justify-content:center');
  box.appendChild(langRow);
  LANGS.forEach(function (l) {
    var b = document.createElement('button');
    b.type = 'button';
    b.textContent = l.label;
    b.setAttribute('data-lang', l.id);
    b.setAttribute('aria-label', l.id === 'zh' ? '简体中文' : (l.id === 'zh-TW' ? '繁體中文' : 'English'));
    b.setAttribute('style', 'border:0;background:transparent;color:color-mix(in srgb, var(--primary-color,#0f766e) 55%, var(--text-color,#111));border-radius:999px;padding:6px 10px;cursor:pointer;font:inherit;min-width:34px;min-height:32px');
    b.addEventListener('click', function (e) {
      e.stopPropagation();
      if (box.classList.contains('is-collapsed')) { expand(); return; }
      collapse();
      if (l.id !== current) setLang(l.id);
    });
    langRow.appendChild(b);
  });
  var fontRow = document.createElement('div');
  fontRow.id = 'site-font-row';
  fontRow.setAttribute('style', 'display:flex;gap:2px;justify-content:center;border-top:1px solid rgba(128,128,128,.25);padding-top:2px');
  FONT_SIZES.forEach(function (f) {
    var b = document.createElement('button');
    b.type = 'button';
    b.textContent = f.label;
    b.setAttribute('data-font', f.id);
    b.setAttribute('aria-label', '字号' + f.label);
    b.setAttribute('style', 'border:0;background:transparent;color:color-mix(in srgb, var(--primary-color,#0f766e) 55%, var(--text-color,#111));border-radius:999px;padding:6px 10px;cursor:pointer;font:inherit;min-width:34px;min-height:32px');
    b.addEventListener('click', function (e) { e.stopPropagation(); applyFontSize(f.id); expand(); });
    fontRow.appendChild(b);
  });
  box.appendChild(fontRow);
  applyFontSize(fontSize);
  document.addEventListener('click', function (e) {
    if (!box.contains(e.target)) collapse();
  });
  document.body.appendChild(box);
  // Mobile: compact translucent pill grouped above back-to-top,
  // clear of content and the safe area; desktop unchanged.
  var pillStyle = document.createElement('style');
  pillStyle.textContent =
    '#site-translate-switch{backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px)}' +
    '#site-translate-switch.is-collapsed button[data-lang]:not(.is-current){display:none}' +
    '#site-translate-switch.is-collapsed #site-font-row{display:none!important}' +
    '#site-translate-switch.is-collapsed{border-radius:999px}' +
    '@media (max-width:767px){' +
    '#site-translate-switch{right:10px!important;bottom:calc(72px + env(safe-area-inset-bottom))!important;' +
    'background:color-mix(in srgb, var(--body-bg,#fff) 82%, transparent)!important;padding:2px!important;' +
    'box-shadow:0 1px 6px rgba(0,0,0,.22)!important;font-size:12px!important}' +
    '#site-translate-switch button{padding:5px 8px!important;min-height:32px}' +
    '.HooeyBackToTop{right:10px!important;bottom:calc(14px + env(safe-area-inset-bottom))!important;' +
    'width:40px!important;height:40px!important;' +
    'background:color-mix(in srgb, var(--body-bg,#fff) 82%, transparent)!important;' +
    'backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px)}}';
  document.head.appendChild(pillStyle);

  function mark() {
    box.querySelectorAll('button[data-lang]').forEach(function (b) {
      var on = b.getAttribute('data-lang') === current;
      b.classList.toggle('is-current', on);
      b.style.background = on ? 'var(--primary-color,#0f766e)' : 'transparent';
      b.style.color = on ? '#fff' : '';
      b.style.fontWeight = on ? '700' : '400';
    });
  }

  function collect() {
    var nodes = [];
    var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, {
      acceptNode: function (node) {
        var p = node.parentElement;
        if (!p || SKIP_TAGS[p.tagName]) return NodeFilter.FILTER_REJECT;
        if (p.closest('#site-translate-switch, .Composer, [contenteditable="true"]')) return NodeFilter.FILTER_REJECT;
        // Private containers on any page: notification and private
        // message dropdowns/lists are never sent out for translation.
        if (p.closest('.NotificationsDropdown, .NotificationList, .DialogList, .DialogListItem')) return NodeFilter.FILTER_REJECT;
        // Usernames/nicknames are never translated.
        if (p.closest('.username, .PostUser, .UserCard, .DiscussionListItem-author, .EventPost-info, .SessionDropdown .Dropdown-toggle, a[href^="/u/"]')) return NodeFilter.FILTER_REJECT;
        // Certified house numbers (e.g. x栋x单元xxxx, incl. in the
        // logged-in display name) are never translated.
        var rawText = (originals.has(node) ? originals.get(node) : node.nodeValue) || '';
        if (/\d+\s*栋[^，。；]{0,12}单元\s*\d{3,4}/.test(rawText) && rawText.trim().length <= 40) return NodeFilter.FILTER_REJECT;
        var text = originals.has(node) ? originals.get(node) : node.nodeValue;
        if (!text || !/[\u4e00-\u9fff]/.test(text)) return NodeFilter.FILTER_REJECT;
        // Segments carrying a phone / flat / ID / email pattern are
        // not sent to external engines (EN). The server enforces
        // the same rule; this keeps them off the wire entirely.
        // 繁體 is local OpenCC, so it is unaffected.
        if (current === 'en' && /((^|\D)1[3-9](?:[ -]?\d){9}(\D|$)|(^|\D)\d{17}[\dXx](\D|$)|[\w.+-]+@[\w-]+\.[\w.]{2,}|\d+\s*栋[^，。；\n]{0,16}单元|单元\s*\d{3,4}\s*室|\d+\s*栋\s*\d{3,4}\s*室)/.test(text)) return NodeFilter.FILTER_REJECT;
        if (current !== 'zh' && appliedLang.get(node) === current) return NodeFilter.FILTER_REJECT;
        return NodeFilter.FILTER_ACCEPT;
      }
    });
    var n;
    while ((n = walker.nextNode())) nodes.push(n);
    return nodes;
  }

  function restore() {
    collect().forEach(function (node) {
      if (originals.has(node)) node.nodeValue = originals.get(node);
    });
    document.querySelectorAll('input[placeholder], textarea[placeholder]').forEach(function (el) {
      if (originals.has(el)) el.setAttribute('placeholder', originals.get(el));
    });
    document.querySelectorAll('option').forEach(function (el) {
      if (originals.has(el)) el.textContent = originals.get(el);
    });
    if (window.__siteTranslateTitle) document.title = window.__siteTranslateTitle;
  }

  function applyDict(exactOnly) {
    collect().forEach(function (node) {
      if (!originals.has(node)) originals.set(node, node.nodeValue);
      var orig = originals.get(node);
      var tr = exactOnly ? (DICT_EN[orig.trim()] || orig.trim()) : dictTranslate(orig.trim());
      if (tr !== orig.trim()) {
        node.nodeValue = orig.replace(orig.trim(), tr);
        appliedLang.set(node, 'en');
      }
    });
    if (!exactOnly) document.querySelectorAll('input[placeholder], textarea[placeholder]').forEach(function (el) {
      if (!originals.has(el)) originals.set(el, el.getAttribute('placeholder'));
      el.setAttribute('placeholder', dictTranslate(originals.get(el)));
    });
    if (!exactOnly) document.querySelectorAll('option').forEach(function (el) {
      if (!originals.has(el)) originals.set(el, el.textContent);
      var o = originals.get(el).trim();
      var m;
      if ((m = o.match(/^(\d+)栋$/))) el.textContent = 'Building ' + m[1];
      else if ((m = o.match(/^([\d一二三四五六七八九十]+)单元$/))) el.textContent = 'Unit ' + ({'一':1,'二':2,'三':3,'四':4,'五':5,'六':6,'七':7,'八':8,'九':9,'十':10}[m[1]] || m[1]);
      else el.textContent = dictTranslate(originals.get(el));
    });
    // Complaint generated text lives in a textarea value (not a text
    // node): translate the fixed template locally. The estate name
    // and the user's own description stay exactly as written and
    // never leave the browser.
    if (!exactOnly) {
      var out = document.getElementById('ch-out');
      if (out && /[\u4e00-\u9fff]/.test(out.value)) {
        var v = out.value
          .replace(/(\d+)栋/g, 'Building $1 ')
          .replace(/([\d一二三四五六七八九十]+)单元/g, function (_, n) { return 'Unit ' + ({'一':1,'二':2,'三':3,'四':4,'五':5,'六':6,'七':7,'八':8,'九':9,'十':10}[n] || n) + ' '; })
          .replace(/(\d+)室/g, 'Room $1')
          .replace(/(\d{4})年(\d{1,2})月(\d{1,2})日/g, '$1-$2-$3');
        out.value = dictTranslate(v)
          .replace(/([^\x00-\xff])(Building|Unit|Room)/g, '$1 $2')
          .replace(/，/g, ', ').replace(/。/g, '. ')
          .replace(/\s+([,.])/g, '$1').replace(/\s{2,}/g, ' ').trim();
      }
      // Regeneration on control change rewrites the Chinese template;
      // re-apply the dictionary right after.
      var helper = document.getElementById('complaint-helper');
      if (helper && !helper.dataset.translateBound) {
        helper.dataset.translateBound = '1';
        helper.addEventListener('change', function () {
          setTimeout(function () { if (current === 'en') applyDict(false); }, 60);
        });
        helper.addEventListener('input', function () {
          setTimeout(function () { if (current === 'en') applyDict(false); }, 60);
        });
      }
    }
    if (!window.__siteTranslateTitle) window.__siteTranslateTitle = document.title;
    document.title = dictTranslate(window.__siteTranslateTitle);
  }

  function apply(lang) {
    if (lang === 'zh' || skipPage() || translating) { if (lang === 'zh') restore(); return; }
    if (lang === 'en') {
      // Local dictionary first on every page: fixed phrases （已经到底啦，
      // fixed phrases, plugin wording) never depend on the upstream engine.
      applyDict(!pluginPage());
      if (pluginPage()) return;
    }
    var nodes = collect();
    if (!nodes.length) return;
    var texts = nodes.map(function (node) {
      if (!originals.has(node)) originals.set(node, node.nodeValue);
      return originals.get(node).trim();
    });
    if (!window.__siteTranslateTitle) window.__siteTranslateTitle = document.title;
    translating = true;
    var untranslated = false;
    // Chunk requests: max 100 strings each.
    var jobs = [];
    for (var i = 0; i < texts.length; i += 100) {
      (function (slice, offset) {
        jobs.push(fetch('/api/site-translate', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
          body: JSON.stringify({ target: lang, texts: slice })
        }).then(function (r) { return r.json(); }).then(function (data) {
          if (!data.translations) return;
          data.translations.forEach(function (tr, j) {
            var node = nodes[offset + j];
            if (node && tr) {
              var orig = originals.get(node);
              node.nodeValue = orig.replace(orig.trim(), tr);
              // Fallback (tr === original, e.g. engine rate-limited):
              // do not mark applied, so a later pass retries it.
              if (tr !== orig.trim()) appliedLang.set(node, lang);
              else untranslated = true;
            }
          });
        }).catch(function () { /* keep original */ }));
      })(texts.slice(i, i + 100), i);
    }
    // Title
    jobs.push(fetch('/api/site-translate', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': csrfToken() },
      body: JSON.stringify({ target: lang, texts: [window.__siteTranslateTitle] })
    }).then(function (r) { return r.json(); }).then(function (data) {
      if (data.translations && data.translations[0]) document.title = data.translations[0];
    }).catch(function () {}));
    Promise.all(jobs).then(function () {
      translating = false;
      if (current !== lang) return;
      // Nodes rendered while translating, or fallback originals:
      // run another pass (bounded retries for fallbacks).
      if (pendingApply) { pendingApply = false; apply(current); }
      else if (untranslated && retryCount < 6) {
        retryCount++;
        setTimeout(function () { if (current === lang) apply(lang); }, 4000);
      } else if (collect().length) { apply(current); }
    });
  }

  function setLang(lang) {
    current = lang;
    retryCount = 0;
    localStorage.setItem('site-translate-lang', lang);
    mark();
    if (LOCALES[lang] !== pageLocale) {
      // Interface locale differs: sync cookie/preference and reload
      // once (login state is cookie-based and survives; scroll is
      // restored below). Content translation re-applies on load.
      syncLocale(lang, reloadKeepingScroll);
      return;
    }
    if (lang === 'zh') restore();
    else apply(lang);
  }

  // SPA: re-apply on DOM changes (debounced), only when not Chinese.
  var timer = null;
  var pendingApply = false;
  var retryCount = 0;
  var observer = new MutationObserver(function () {
    if (current === 'zh') return;
    if (translating) { pendingApply = true; return; }
    clearTimeout(timer);
    timer = setTimeout(function () { apply(current); }, 600);
  });
  observer.observe(document.body, { childList: true, subtree: true });

  mark();
  // Restore scroll position after a locale-sync reload.
  try {
    var savedScroll = sessionStorage.getItem('site-translate-scroll');
    if (savedScroll !== null) {
      sessionStorage.removeItem('site-translate-scroll');
      setTimeout(function () { window.scrollTo(0, parseInt(savedScroll, 10) || 0); }, 300);
    }
  } catch (e) {}
  // Existing pill users whose interface locale never synced: align
  // once (guarded so a failed preference save cannot loop).
  if (LOCALES[current] !== pageLocale &&
      sessionStorage.getItem('site-translate-locale-synced') !== LOCALES[current]) {
    try { sessionStorage.setItem('site-translate-locale-synced', LOCALES[current]); } catch (e) {}
    syncLocale(current, reloadKeepingScroll);
    return;
  }
  if (current !== 'zh') {
    // Wait for Flarum app render.
    setTimeout(function () { apply(current); }, 800);
    setTimeout(function () { apply(current); }, 2500);
  }
  }
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();

module.exports = {};
