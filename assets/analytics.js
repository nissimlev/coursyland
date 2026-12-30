/* ============================================================
   קורסילנד — Google Analytics 4 + Meta Pixel + באנר הסכמה
   ------------------------------------------------------------
   עקרון: איסוף נתונים הוא OPT-IN בלבד.
   כל עוד המבקר לא אישר במפורש — לא נטען gtag, לא נטען fbq,
   לא נשלחת שום בקשה ל-Google או ל-Facebook, ולא נשמרת אף עוגיית
   אנליטיקה/פרסום.

   Meta Pixel נטען רק בדפים שמפורטים ב-META_PIXEL_PAGES — לא בכל
   האתר. להוספת דף — מוסיפים את הנתיב שלו למערך, לא הופכים את זה
   לגלובלי.

   להחלפת נכס GA — יש לשנות רק את GA_MEASUREMENT_ID.
   ============================================================ */
(function () {
  'use strict';

  var GA_MEASUREMENT_ID = 'G-68WQD2QLSZ';
  var STORAGE_KEY       = 'coursyland.consent.v1';
  var PRIVACY_URL       = '/מסמכים/files/privacy.html';

  /* Meta Pixel (Facebook) — מדידת פרסום/רימרקטינג.
     בכוונה מוגבל לדפי נחיתה ספציפיים, לא לכל האתר.
     כל דף מגדיר את הפיקסל שלו (id), ואופציונלית אירוע נוסף
     שיישלח אחרי PageView (event: [שם, פרמטרים]).
     eventGuard (אופציונלי) מגן על האירוע מספירה שגויה:
       from — האירוע נשלח רק למי שהגיע מאחד הדומיינים האלה (referrer),
              או עם ?paid=1 בכתובת (גיבוי, אם ספק הסליקה לא מעביר referrer)
       once — מפתח; האירוע נשלח פעם אחת בלבד לכל דפדפן (רענון לא נספר)
     noBanner (אופציונלי) — הדף לא מציג באנר ומודד כל עוד המבקר לא סירב
              במפורש (לדפי תודה, אחרי שהמבקר כבר אישר בדף המכירה)
     clickEvent (אופציונלי) — { selector, event }: אירוע שנשלח בלחיצה על קישור
              שתואם ל-selector (למשל InitiateCheckout על כפתור התשלום). נשלח רק
              אם הפיקסל כבר נטען (כלומר אחרי הסכמה). הניווט מתעכב 300ms כדי
              שהאירוע יספיק לצאת לפני שהדפדפן עוזב את הדף.
     להוספת דף נוסף — הוסיפו רשומה למערך הזה בלבד. */
  var META_PIXEL_PAGES = [
    { path: '/pages/dikla-teler/present-of-gaps.html', id: '795788145571339' },
    /* דף התודה של WD40 — "הפיקסל של ניסים לוי", צפייה ואירוע רכישה במחיר ההשקה.
       הרכישה נספרת רק למי שהגיע מדף התשלום של iCount, ופעם אחת לדפדפן,
       כדי שפתיחה ישירה של הדף (גם של ניסים עצמו) או רענון לא ייספרו כמכירה. */
    { path: '/pages/wd40-thankyou', id: '389818648052641',
      event: ['Purchase', { value: 390, currency: 'ILS', content_name: 'WD40' }],
      eventGuard: { from: ['icount.co.il'], once: 'wd40-purchase' },
      /* בלי באנר: הקונה כבר אישר בדף המכירה. מי שסירב במפורש — לא נמדד */
      noBanner: true },
    /* דף המכירה של WD40 — אותו פיקסל, צפייה בלבד */
    { path: '/pages/wd40/', id: '389818648052641' },
    /* דף התודה של "סוד המטוטלת" (לימור אזולאי) — הפיקסל של לימור, אירוע רכישה.
       אותה הגנה כמו ב-WD40: רק למי שהגיע מ-iCount, ופעם אחת לדפדפן.
       חייב להופיע לפני '/pages/limor/' (הנתיב הזה לא מכיל אותו, אבל שומרים סדר). */
    { path: '/pages/limor-thankyou', id: '977123618992822',
      event: ['Purchase', { value: 297, currency: 'ILS', content_name: 'סוד המטוטלת' }],
      eventGuard: { from: ['icount.co.il'], once: 'limor-purchase' },
      noBanner: true },
    /* דף המכירה של "סוד המטוטלת" — צפייה, ו-InitiateCheckout בלחיצה על
       הכפתור שמוביל לתשלום ב-iCount */
    { path: '/pages/limor/', id: '977123618992822',
      clickEvent: { selector: 'a[href*="icount.co.il"]',
        event: ['InitiateCheckout', { value: 297, currency: 'ILS', content_name: 'סוד המטוטלת' }] } }
  ];

  /* ---------- בדיקות סביבה ---------- */

  function measurable() {
    if (GA_MEASUREMENT_ID === 'G-XXXXXXXXXX') return false;
    if (!/^G-[A-Z0-9]{6,}$/.test(GA_MEASUREMENT_ID)) return false;
    if (location.protocol === 'file:') return false;
    var h = location.hostname;
    if (h === 'localhost' || h === '127.0.0.1' || h === '' || h.endsWith('.local')) return false;
    if (/^\/(dashboard|admintools)\//.test(location.pathname)) return false;
    return true;
  }

  /* ---------- שמירת הבחירה ---------- */

  function readChoice() {
    try { return localStorage.getItem(STORAGE_KEY); } catch (e) { return null; }
  }
  function writeChoice(v) {
    try { localStorage.setItem(STORAGE_KEY, v); } catch (e) { /* מצב פרטי — לא קריטי */ }
  }

  /* ---------- טעינת GA4 ---------- */

  var loaded = false;
  function loadGA() {
    if (loaded || !measurable()) return;
    loaded = true;

    window.dataLayer = window.dataLayer || [];
    window.gtag = function () { window.dataLayer.push(arguments); };

    window.gtag('js', new Date());
    window.gtag('consent', 'default', {
      ad_storage: 'denied',
      ad_user_data: 'denied',
      ad_personalization: 'denied',
      analytics_storage: 'granted'
    });
    window.gtag('config', GA_MEASUREMENT_ID);

    var s = document.createElement('script');
    s.async = true;
    s.src = 'https://www.googletagmanager.com/gtag/js?id=' + GA_MEASUREMENT_ID;
    document.head.appendChild(s);
  }

  /* ---------- טעינת Meta Pixel (מוגבל לדפים ב-META_PIXEL_PAGES) ---------- */

  /* מחזיר את רשומת הפיקסל של הדף הנוכחי, או null */
  function metaPixelApplies() {
    var path = location.pathname;
    for (var i = 0; i < META_PIXEL_PAGES.length; i++) {
      if (path.indexOf(META_PIXEL_PAGES[i].path) !== -1) return META_PIXEL_PAGES[i];
    }
    return null;
  }

  /* האם לשלוח את האירוע הנוסף של הדף (למשל Purchase) לפי eventGuard */
  var EVENT_SENT_PREFIX = 'coursyland.event.';
  function metaEventAllowed(page) {
    var g = page.eventGuard;
    if (!g) return true;
    if (g.from) {
      var ref = '';
      try { ref = new URL(document.referrer).hostname; } catch (e) { /* אין referrer */ }
      var fromAllowed = false;
      for (var i = 0; i < g.from.length; i++) {
        if (ref === g.from[i] || ref.endsWith('.' + g.from[i])) fromAllowed = true;
      }
      if (!fromAllowed && !/[?&]paid=1(&|$)/.test(location.search)) return false;
    }
    if (g.once) {
      try { if (localStorage.getItem(EVENT_SENT_PREFIX + g.once)) return false; } catch (e) { /* מצב פרטי */ }
    }
    return true;
  }
  function markMetaEventSent(page) {
    if (!page.eventGuard || !page.eventGuard.once) return;
    try { localStorage.setItem(EVENT_SENT_PREFIX + page.eventGuard.once, String(Date.now())); } catch (e) { /* מצב פרטי */ }
  }

  var metaLoaded = false;
  function loadMetaPixel() {
    var page = metaPixelApplies();
    if (metaLoaded || !measurable() || !page) return;
    metaLoaded = true;

    /* fbq לא מוגדר בכלל עד שיש הסכמה — כלומר שום קריאה לא יכולה
       לצאת ל-Facebook לפני הרגע הזה, בדיוק כמו gtag למעלה. */
    !function (f, b, e, v, n, t, s) {
      if (f.fbq) return;
      n = f.fbq = function () {
        n.callMethod ? n.callMethod.apply(n, arguments) : n.queue.push(arguments);
      };
      if (!f._fbq) f._fbq = n;
      n.push = n; n.loaded = true; n.version = '2.0'; n.queue = [];
      t = b.createElement(e); t.async = true; t.src = v;
      s = b.getElementsByTagName(e)[0]; s.parentNode.insertBefore(t, s);
    }(window, document, 'script', 'https://connect.facebook.net/en_US/fbevents.js');

    window.fbq('consent', 'grant');
    window.fbq('init', page.id);
    window.fbq('track', 'PageView');
    if (page.event && metaEventAllowed(page)) {
      window.fbq('track', page.event[0], page.event[1]);
      markMetaEventSent(page);
    }
    if (page.clickEvent) bindMetaClickEvent(page.clickEvent);
  }

  /* אירוע בלחיצה על קישור (clickEvent) — נרשם רק אחרי שהפיקסל נטען */
  function bindMetaClickEvent(ce) {
    document.addEventListener('click', function (e) {
      var a = e.target && e.target.closest ? e.target.closest(ce.selector) : null;
      if (!a || typeof window.fbq !== 'function') return;
      window.fbq('track', ce.event[0], ce.event[1]);
      /* פתיחה בטאב חדש או לחיצה עם מקש — לא נוגעים בניווט */
      if (a.target && a.target !== '_self') return;
      if (e.defaultPrevented || e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey) return;
      e.preventDefault();
      var href = a.href;
      setTimeout(function () { location.href = href; }, 300);
    });
  }

  /* ---------- עיצוב הבאנר ---------- */

  var CSS = [
    '.cl-consent{position:fixed;inset-inline:0;bottom:0;z-index:2147483000;',
    'display:flex;justify-content:center;padding:14px;pointer-events:none;',
    'font-family:Heebo,"Segoe UI",Arial,"Noto Sans Hebrew",sans-serif;direction:rtl}',
    '.cl-consent-card{pointer-events:auto;max-width:760px;width:100%;background:#ffffff;',
    'color:#1a1330;border:1px solid #d9d2e6;border-radius:14px;',
    'box-shadow:0 12px 40px rgba(20,0,30,.28);padding:20px 22px;',
    'display:flex;flex-wrap:wrap;align-items:center;gap:14px 18px;text-align:right}',
    '.cl-consent-text{flex:1 1 340px;font-size:15px;line-height:1.6;margin:0}',
    '.cl-consent-text a{color:#6b21a8;text-decoration:underline}',
    '.cl-consent-actions{display:flex;gap:10px;flex-wrap:wrap}',
    '.cl-consent-btn{font:inherit;font-size:15px;font-weight:700;cursor:pointer;',
    'border-radius:10px;padding:11px 20px;border:1.5px solid transparent;line-height:1.2}',
    '.cl-consent-btn:focus-visible{outline:3px solid #6b21a8;outline-offset:2px}',
    '.cl-consent-yes{background:#6b21a8;color:#fff}',
    '.cl-consent-yes:hover{background:#571888}',
    '.cl-consent-no{background:#fff;color:#3d2b52;border-color:#c9bfd8}',
    '.cl-consent-no:hover{background:#f4f0f8}',
    '.cl-consent-link{background:none;border:none;padding:0;font:inherit;font-size:14px;',
    'color:inherit;opacity:.75;text-decoration:underline;cursor:pointer}',
    '.cl-consent-link:focus-visible{outline:2px solid currentColor;outline-offset:2px}',
    '@media(max-width:560px){.cl-consent-card{padding:16px}.cl-consent-actions{width:100%}',
    '.cl-consent-btn{flex:1 1 auto}}'
  ].join('');

  function injectCSS() {
    if (document.getElementById('cl-consent-css')) return;
    var st = document.createElement('style');
    st.id = 'cl-consent-css';
    st.textContent = CSS;
    document.head.appendChild(st);
  }

  /* ---------- הבאנר ---------- */

  var banner = null;

  function closeBanner() {
    if (banner && banner.parentNode) banner.parentNode.removeChild(banner);
    banner = null;
  }

  function showBanner() {
    if (banner) return;
    injectCSS();

    banner = document.createElement('div');
    banner.className = 'cl-consent';
    banner.setAttribute('role', 'dialog');
    banner.setAttribute('aria-labelledby', 'cl-consent-title');

    var card = document.createElement('div');
    card.className = 'cl-consent-card';

    var text = document.createElement('p');
    text.className = 'cl-consent-text';
    text.id = 'cl-consent-title';
    var msg = 'אנחנו משתמשים ב-Google Analytics כדי להבין איך משתמשים באתר ולשפר אותו. ';
    if (metaPixelApplies()) {
      msg += 'בדף הזה אנחנו משתמשים גם בפיקסל פרסום של Facebook (Meta), לצורך מדידת פרסום ורימרקטינג. ' +
        'לא נאסף מידע מזהה, ורק אם תאשרו יופעל גם פרסום מותאם אישית ברשתות כמו פייסבוק. ';
    } else {
      msg += 'לא נאסף מידע מזהה, ואין פרסום מותאם אישית. ';
    }
    text.innerHTML = msg + '<a href="' + PRIVACY_URL + '">למדיניות הפרטיות</a>';

    var actions = document.createElement('div');
    actions.className = 'cl-consent-actions';

    var yes = document.createElement('button');
    yes.type = 'button';
    yes.className = 'cl-consent-btn cl-consent-yes';
    yes.textContent = 'אני מאשר';
    yes.onclick = function () { writeChoice('granted'); closeBanner(); loadGA(); loadMetaPixel(); };

    var no = document.createElement('button');
    no.type = 'button';
    no.className = 'cl-consent-btn cl-consent-no';
    no.textContent = 'רק ההכרחי';
    no.onclick = function () { writeChoice('denied'); closeBanner(); };

    actions.appendChild(yes);
    actions.appendChild(no);
    card.appendChild(text);
    card.appendChild(actions);
    banner.appendChild(card);
    document.body.appendChild(banner);
    yes.focus();
  }

  /* ---------- קישור "הגדרות פרטיות" בתחתית הדף ---------- */

  function addSettingsLink() {
    injectCSS();
    var host = document.querySelector('footer') ||
               document.querySelector('.wrap') ||
               document.body;

    var wrapper = document.createElement('div');
    wrapper.style.marginTop = '10px';
    wrapper.style.fontSize = '14px';

    var btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'cl-consent-link';
    btn.textContent = 'הגדרות פרטיות';
    btn.onclick = function () { showBanner(); };

    wrapper.appendChild(btn);
    host.appendChild(wrapper);
  }

  /* ---------- API גלובלי ---------- */

  window.coursylandConsent = {
    status: function () { return readChoice() || 'unset'; },
    open:   showBanner,
    grant:  function () { writeChoice('granted'); closeBanner(); loadGA(); loadMetaPixel(); },
    revoke: function () { writeChoice('denied'); closeBanner(); }
  };

  /* ---------- הפעלה ---------- */

  function init() {
    if (!measurable()) return;      // סביבת פיתוח / אזור ניהול — אין באנר ואין מדידה
    addSettingsLink();
    var choice = readChoice();
    var page = metaPixelApplies();
    if (choice === 'granted' || (page && page.noBanner && choice !== 'denied')) { loadGA(); loadMetaPixel(); }
    else if (choice !== 'denied') showBanner();
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();
