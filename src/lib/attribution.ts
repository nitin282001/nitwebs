// First-touch lead attribution: where a visitor came from and which page they
// landed on. Captured once per browser session at app start (before any
// in-app navigation changes the URL), then sent along with form submissions.

const STORAGE_KEY = "nitwebs_attribution";

interface FirstTouch {
  referrer: string;
  landingPage: string;
  utmSource: string;
  utmMedium: string;
  utmCampaign: string;
}

export interface LeadMeta extends FirstTouch {
  pageUrl: string;
  timezone: string;
  language: string;
}

export function captureAttribution() {
  try {
    if (sessionStorage.getItem(STORAGE_KEY)) return;
    const url = new URL(window.location.href);
    const params = url.searchParams;
    // A referrer from our own site is not a traffic source.
    const referrer = document.referrer && !document.referrer.startsWith(window.location.origin) ? document.referrer : "";
    const firstTouch: FirstTouch = {
      referrer,
      landingPage: url.pathname + url.search,
      utmSource: params.get("utm_source") || "",
      utmMedium: params.get("utm_medium") || "",
      utmCampaign: params.get("utm_campaign") || "",
    };
    sessionStorage.setItem(STORAGE_KEY, JSON.stringify(firstTouch));
  } catch {
    // Storage blocked (privacy mode etc.) — attribution is best-effort.
  }
}

export function getLeadMeta(): LeadMeta {
  let firstTouch: Partial<FirstTouch> = {};
  try {
    firstTouch = JSON.parse(sessionStorage.getItem(STORAGE_KEY) || "{}");
  } catch {
    // ignore
  }
  let timezone = "";
  try {
    timezone = Intl.DateTimeFormat().resolvedOptions().timeZone || "";
  } catch {
    // ignore
  }
  return {
    referrer: firstTouch.referrer || "",
    landingPage: firstTouch.landingPage || "",
    utmSource: firstTouch.utmSource || "",
    utmMedium: firstTouch.utmMedium || "",
    utmCampaign: firstTouch.utmCampaign || "",
    pageUrl: window.location.pathname + window.location.search,
    timezone,
    language: navigator.language || "",
  };
}
