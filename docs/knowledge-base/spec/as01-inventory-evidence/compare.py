from playwright.sync_api import sync_playwright
from pathlib import Path
import sys
from urllib.parse import urlparse, parse_qs
import json

root = Path(sys.argv[1]).resolve(strict=True)
state = dict(
    logged_in=True,
    user_id=71001,
    tenant_id=81001,
    user_email="as01@example.invalid",
    node_id=91001,
    node_name="AS01-A",
    enabled=True,
    dns_enabled=True,
    connected=True,
    role="gateway",
)


def intercept(route):
    r = route.request
    u = urlparse(r.url)
    p = parse_qs(u.query).get("path", [u.path])[0]
    if (
        u.hostname == "127.0.0.1"
        and u.path.startswith("/gui/")
        and r.resource_type in ["document", "script", "stylesheet", "font", "image"]
    ):
        f = root / ("index.html" if r.resource_type == "document" else u.path[5:])
        if root in f.resolve().parents and f.is_file():
            return route.fulfill(path=f)
        return route.fulfill(status=404)
    if r.resource_type not in ["fetch", "xhr"]:
        return route.abort()
    try:
        b = r.post_data_json or {}
    except:
        b = {}
    method = b.get("method", "")
    name = (b.get("params") or {}).get("name", "")
    calls.append([r.method, p, method, name])
    if late and ("completions" in p or p.endswith("/chat")):
        delayed.append(route)
        return
    resp = dict(code=0, success=True, data=state)
    if "tenants" in p:
        resp["data"] = [dict(id=81001, tenant_id=81001, slug="as01", name="AS01")]
    if "nodes" in p:
        resp["data"] = [
            dict(id=n, node_id=n, name="AS01-" + a, node_name="AS01-" + a, status=2)
            for n, a in [(91001, "A"), (91002, "B")]
        ]
    if p.endswith("/mcp"):
        resp = dict(
            jsonrpc="2.0",
            id=b.get("id"),
            result={
                "tools": [
                    dict(
                        name="set_local_acceleration",
                        inputSchema={
                            "type": "object",
                            "properties": {"enabled": {"type": "boolean"}},
                            "required": ["enabled"],
                        },
                    )
                ]
            }
            if method == "tools/list"
            else {"content": [dict(type="text", text=json.dumps(state))]},
        )
    if "completions" in p or p.endswith("/ai/proxy"):
        delta = {
            "tool_calls": [
                dict(
                    index=0,
                    id="D1",
                    type="function",
                    function=dict(
                        name="set_local_acceleration", arguments='{"enabled":false}'
                    ),
                )
            ]
        }
        return route.fulfill(
            content_type="text/event-stream",
            body="data: "
            + json.dumps(
                dict(choices=[dict(index=0, delta=delta, finish_reason="tool_calls")])
            )
            + "\n\ndata: [DONE]\n\n",
        )
    if p.endswith("/chat"):
        result = dict(
            proposal=dict(
                id="D1",
                kind="local_acceleration_toggle",
                title="关闭本机 DNS 加速",
                summary="AS01-A",
                payload={"enabled": False},
            )
        )
        return route.fulfill(
            content_type="text/plain",
            body='0:"请核对变更"\na:'
            + json.dumps(dict(toolCallId="D1", result=result))
            + '\nd:{"finishReason":"stop"}\n',
        )
    return route.fulfill(json=resp)


with sync_playwright() as pw:
    browser = pw.chromium.launch()
    for path in [
        "lite",
        "local/home",
        "local/diagnostics",
        "cloud/dashboard",
        "switch",
        "late-lite",
        "late-cloud",
    ]:
        start = {
            "switch": "lite",
            "late-lite": "lite",
            "late-cloud": "cloud/dashboard",
        }.get(path, path)
        late = path.startswith("late")
        delayed = []
        calls = []
        errors = []
        page = browser.new_page(
            viewport={"width": 1440, "height": 900}, service_workers="block"
        )
        page.set_default_timeout(4000)
        page.route("**/*", intercept)
        page.on("pageerror", lambda e: errors.append(str(e)[:60]))
        page.add_init_script(
            """localStorage.setItem('mynet_local_byok_ai_v1', JSON.stringify({provider:'custom',model:'as01',baseUrl:'http://127.0.0.1:8096/v1'}))"""
        )
        page.goto("http://127.0.0.1:8096/gui/" + start, timeout=12000)
        button = (
            page.get_by_text("AI 排障", exact=True)
            if start.endswith("diagnostics")
            else page.locator(".ai-fab")
        )
        button.first.click()
        box = page.locator('textarea[placeholder^="输入 /"]:visible').first
        box.fill("关闭本机 DNS 加速")
        calls.clear()
        box.press("Enter")

        def body():
            return page.locator("body").inner_text()

        def close():
            page.locator(".q-dialog .q-toolbar button").filter(
                has_text="close"
            ).last.click()
            page.wait_for_timeout(400)

        result = {"entry": path}
        if late:
            for _ in range(50):
                page.wait_for_timeout(50)
                if delayed:
                    break
            assert len(delayed) == 1
            page.locator(".q-dialog button").filter(has_text="stop").last.click()
            late = False
            intercept(delayed.pop())
            page.wait_for_timeout(500)
            result.update(
                late_card="待确认" in body(),
                stop_available="stop" in body(),
                input_enabled=box.is_enabled(),
            )
        else:
            page.get_by_text("待确认", exact=True).first.wait_for()
            result.update(
                target="当前本机"
                if "当前本机" in body()
                else (
                    "AS01-A (fixture)"
                    if "AS01-A" in page.locator(".q-dialog").last.inner_text()
                    else "unknown"
                ),
                questions=page.locator(".iq-card:visible").count(),
                cancel=page.get_by_text("取消", exact=True).count(),
                dns_preflight=sum(
                    "acceleration" in c[1] or "acceleration" in c[3] for c in calls
                ),
            )
            if path == "switch":
                close()
                page.locator(".ex-dev-item").filter(has_text="AS01-B").click()
                assert "AS01-B" in page.locator(".ex-dev-item.active").inner_text()
                button.first.click()
                page.wait_for_timeout(350)
                result.update(
                    after_select_B_pending="待确认" in body(),
                    still_local="目标：当前本机" in body(),
                )
                close()
                page.locator(".extreme-switch-btn").click()
                page.wait_for_url("**/local/home")
                page.locator(".ai-fab").first.click()
                page.wait_for_timeout(400)
                result.update(
                    after_layout_pending="待确认" in body(),
                    history="关闭本机 DNS 加速" in body(),
                )
            elif result["cancel"]:
                page.get_by_text("取消", exact=True).first.click()
                page.wait_for_timeout(250)
                result.update(cancelled="已取消" in body(), pending="待确认" in body())
            else:
                close()
                button.first.click()
                page.wait_for_timeout(300)
                result.update(reopened_pending="待确认" in body())
        result["dns_write_requests"] = sum(
            (c[0] != "GET" and "acceleration" in c[1])
            or c[3] == "set_local_acceleration"
            for c in calls
        )
        result["page_errors"] = errors
        result["dns_writes_only_checked"] = True
        assert result["dns_write_requests"] == 0 and not errors
        print(json.dumps(result, ensure_ascii=False), flush=True)
        page.close()
    browser.close()
