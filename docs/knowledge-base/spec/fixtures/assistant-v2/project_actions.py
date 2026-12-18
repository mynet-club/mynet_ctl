"""Generate or compare the checked-in AS03 projections without a runtime CTL dependency."""
import argparse
import json
from pathlib import Path

SPEC = Path(__file__).resolve().parents[2]
ROOT = SPEC.parents[3]
GO_FIELDS = (
    "schema_version", "action_id", "action_version", "title_zh", "description_zh",
    "scope", "access", "risk_level", "target_binding", "required_capability",
    "required_permission", "confirmation_policy", "condition_order", "sensitive_output_fields",
)
REPAIR_TOOLS = {"check": "run_local_check", "parity": "run_local_parity", "status": "get_local_status"}


def project(doc):
    go = []
    for item in doc["actions"]:
        legacy = item["legacy_mappings"]
        tools = set(legacy.get("mcp_tools", []))
        tools.update(b["tool"] for b in legacy.get("mcp_branches", []))
        for repair in legacy.get("repair_actions", []):
            tools.add(REPAIR_TOOLS.get(repair, "run_local_repair"))
        if len(tools) > 1:
            raise ValueError(f"ambiguous tool mapping for {item['action_id']}")
        # Known actions with no local execution adapter are rejected as unsupported.
        row = {k: item[k] for k in GO_FIELDS if k in item}
        if tools:
            row["mcp_tool"] = tools.pop()
        go.append(row)
    return {
        ROOT / "mynet_agent/mynetd/localapi/action_registry.generated.json": go,
        ROOT / "mynet_gui/src/services/ai/actionRegistry.generated.json": doc,
    }


def verify(doc, write=False):
    errors = []
    for path, value in project(doc).items():
        if write:
            path.write_text(json.dumps(value, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
        if not path.is_file() or json.loads(path.read_text(encoding="utf-8")) != value:
            errors.append(f"CI FAIL: stale action projection {path}. Run project_actions.py --write")
    return errors


if __name__ == "__main__":
    parser = argparse.ArgumentParser()
    parser.add_argument("--write", action="store_true")
    args = parser.parse_args()
    errors = verify(json.loads((SPEC / "schemas/action-registry.json").read_text(encoding="utf-8")), args.write)
    if errors:
        raise SystemExit("\n".join(errors))
