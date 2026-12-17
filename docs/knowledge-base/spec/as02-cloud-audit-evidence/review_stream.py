"""Pass the isolated mynet_gui dist/spa path. No outgoing service requests."""

import json
import sys
from pathlib import Path
from urllib.parse import urlparse, parse_qs
from playwright.sync_api import sync_playwright

root = Path(sys.argv[1]).resolve(strict=True)


def intercept(route):
    req = route.request
    u = urlparse(req.url)
    if req.resource_type in ("script", "stylesheet", "font", "image", "document"):
        f = root / ("index.html" if req.resource_type == "document" else u.path[5:])
        if root in f.resolve().parents and f.is_file():
            return route.fulfill(path=f)
        return route.abort()
    p = parse_qs(u.query).get("path", [u.path])[0]
    data = dict(
        logged_in=True,
        user_id=71001,
        tenant_id=81001,
        user_email="test@example.invalid",
    )
    if "tenants" in p:
        data = [dict(id=81001, tenant_id=81001, slug="fixture", name="fixture")]
    if p.endswith("/user-ai/ask"):
        calls.append("ask")
        data = dict(answer="fixture-sync")
    return route.fulfill(json=dict(success=True, code=0, data=data))


with sync_playwright() as pw:
    browser = pw.chromium.launch()
    for case in ["401", "402", "403", "429", "503", "partial", "tool"]:
        calls = []
        page = browser.new_page(service_workers="block")
        page.set_default_timeout(5000)
        page.route("**/*", intercept)
        page.add_init_script(
            "window.fixtureCase="
            + json.dumps(case)
            + ";"
            + r"""
        window.streamCount=0;
        const original=window.fetch.bind(window);
        window.fetch=async (url, options)=>{
          if (!decodeURIComponent(String(url)).includes('/ai-stream/chat')) return original(url,options);
          window.streamCount++;
          if (Number(window.fixtureCase)) return new Response('{}',{status:Number(window.fixtureCase)});
          const frame=window.fixtureCase==='partial'?'0:"fixture-partial"\n':'9:{"toolCallId":"a","toolName":"fixture-read","args":{}}\n';
          return new Response(new ReadableStream({start(c){
            c.enqueue(new TextEncoder().encode(frame));
            setTimeout(()=>c.error(new TypeError('fixture disconnect')),350);
          }}), {headers:{'Content-Type':'text/plain'}});
        };
        """
        )
        page.goto("http://127.0.0.1:8096/gui/cloud/dashboard", timeout=15000)
        page.locator(".ai-fab").first.click()
        box = page.locator('textarea[placeholder^="输入 /"]:visible').first
        box.fill("介绍设备列表")
        box.press("Enter")
        page.wait_for_function("window.streamCount > 0")
        if case == "partial":
            page.get_by_text("fixture-partial", exact=True).first.wait_for(timeout=1200)
        page.wait_for_timeout(1100)
        print(
            json.dumps(
                dict(
                    case=case,
                    stream=page.evaluate("window.streamCount"),
                    sync=len(calls),
                )
            ),
            flush=True,
        )
        page.close()
    browser.close()
