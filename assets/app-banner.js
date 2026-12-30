/**
 * "Get our app" banner for phones: a slim bar at the top of the website. Settings: window.apptivraBanner =
 * {title, text, package, scheme, playUrl, appStoreUrl}. Opens the same product or category in the app when it is
 * installed (Android), else the store page. Sends nothing anywhere; closing it is remembered in this browser.
 */
(function () {
  var c = window.apptivraBanner;
  if (!c || window.apptivraBannerShown) return;
  var ua = navigator.userAgent;
  var android = /Android/i.test(ua);
  var ios = /iPhone|iPod/i.test(ua);
  if (!android && !ios) return;
  // Inside our own app, or another app's built-in web page.
  if (/AppTivraApp|; wv\)/i.test(ua) || /[?&]apptivra_app=1/.test(location.search) || document.cookie.indexOf("apptivra_app_view") > -1) return;
  // Never in the way of paying.
  if (/\/(checkouts?|cart|order-received|order-pay)(\/|$)/i.test(location.pathname)) return;
  // Safari on iPhone shows Apple's own banner when the page has its tag.
  if (ios && /Safari/i.test(ua) && !/CriOS|FxiOS|EdgiOS/i.test(ua) && document.querySelector('meta[name="apple-itunes-app"]')) return;
  var store = android ? c.playUrl : c.appStoreUrl;
  if (!store) return;
  var KEY = "apptivra_banner_closed";
  try {
    if (Date.now() - Number(localStorage.getItem(KEY) || 0) < 14 * 864e5) return;
  } catch (e) {}

  /** This page inside the app: "product/x", "collection/x" or "" (Home). */
  function appPath() {
    var p = location.pathname.replace(/^\/+|\/+$/g, "").split("/");
    var i = p.indexOf("products");
    if (i > -1 && p[i + 1]) return "product/" + p[i + 1];
    if (p[0] === "product" && p[1]) return "product/" + p[1];
    if (p[0] === "product-category" && p[1]) return "collection/" + p[p.length - 1];
    i = p.indexOf("collections");
    return i > -1 && p[i + 1] ? "collection/" + p[i + 1] : "";
  }
  function link() {
    if (!android || !c.package || !c.scheme) return store;
    return "intent://" + (appPath() || "/") + "#Intent;scheme=" + c.scheme + ";package=" + c.package + ";S.browser_fallback_url=" + encodeURIComponent(store) + ";end";
  }

  function el(tag, css, text) {
    var n = document.createElement(tag);
    n.style.cssText = css;
    if (text) n.textContent = text;
    return n;
  }
  function show() {
    window.apptivraBannerShown = true;
    var font = "font-family:-apple-system,BlinkMacSystemFont,Roboto,sans-serif;";
    var bar = el("div", "all:initial;display:flex;align-items:center;gap:10px;box-sizing:border-box;width:100%;padding:10px 12px;background:#fff;color:#1c1917;border-bottom:1px solid #e7e5e4;" + font);
    bar.setAttribute("role", "region");
    bar.setAttribute("aria-label", c.title);
    var x = el("button", "all:unset;cursor:pointer;font-size:20px;line-height:1;padding:8px 6px;color:#78716c;" + font, "×");
    x.setAttribute("aria-label", "Close");
    x.onclick = function () {
      bar.remove();
      try {
        localStorage.setItem(KEY, String(Date.now()));
      } catch (e) {}
    };
    bar.appendChild(x);
    var icon = document.querySelector('link[rel="apple-touch-icon"]') || document.querySelector('link[rel~="icon"]');
    if (icon && icon.href) {
      var img = el("img", "width:40px;height:40px;border-radius:9px;object-fit:cover;flex:none;");
      img.alt = "";
      img.onerror = function () {
        img.remove();
      };
      img.src = icon.href;
      bar.appendChild(img);
    }
    var words = el("div", "flex:1;min-width:0;" + font);
    words.appendChild(el("div", "font-size:14px;font-weight:600;line-height:1.3;color:#1c1917;" + font, c.title));
    if (c.text) words.appendChild(el("div", "font-size:12px;line-height:1.35;color:#57534e;" + font, c.text));
    bar.appendChild(words);
    var a = el("a", "flex:none;font-size:14px;font-weight:600;text-decoration:none;color:#fff;background:#1c1917;border-radius:999px;padding:9px 16px;" + font, "Open app");
    a.href = link();
    bar.appendChild(a);
    document.body.insertBefore(bar, document.body.firstChild);
  }
  if (document.body) show();
  else document.addEventListener("DOMContentLoaded", show);
})();
