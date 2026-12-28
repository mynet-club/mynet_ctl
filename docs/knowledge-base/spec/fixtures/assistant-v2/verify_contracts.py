#!/usr/bin/env python3
"""AS03 contract & CI verification for MyNet Assistant v2.0.

Pure Python 3 stdlib (zero external dependencies, offline-safe).
Validates:
  1. All 5 versioned JSON Schemas (Draft 2020-12 subset + meta checks)
  2. All valid fixtures pass their target schema
  3. All invalid fixtures fail their target schema
  4. Canonical action-registry.json passes schema + semantic invariants
  5. Cross-repo write classification gate:
     - Every MCP tool in mynet_agent is classified in action-registry.json
     - Every mutating MCP tool in mynet_agent maps to access in {write, hybrid}
     - Every GUI BYO tool, ActionProposalKind, and REPAIR_ACTIONS ID is classified
     - GUI actionRegistry.ts stays in sync with action-registry.json
  6. Negative mutation self-tests proving CI fails when a write tool is unclassified
"""

from __future__ import annotations

import copy
import datetime
import json
import re
import sys
from pathlib import Path
from typing import Any

HERE = Path(__file__).resolve().parent
SPEC_DIR = HERE.parents[1]
SCHEMAS_DIR = SPEC_DIR / "schemas"
WORKSPACE_ROOT = SPEC_DIR.parents[3]


def _is_int(val: Any) -> bool:
    return isinstance(val, int) and not isinstance(val, bool)


def _is_number(val: Any) -> bool:
    return isinstance(val, (int, float)) and not isinstance(val, bool)


def _is_datetime(val: str) -> bool:
    if "T" not in val:
        return False
    try:
        datetime.datetime.fromisoformat(val.replace("Z", "+00:00"))
        return True
    except ValueError:
        return False


def resolve_ref(ref: str, root_schema: dict[str, Any], registry: dict[str, dict[str, Any]]) -> dict[str, Any]:
    if ref.startswith("#/$defs/"):
        key = ref.split("/", 2)[2]
        return root_schema["$defs"][key]
    if ref.startswith("#/"):
        parts = ref[2:].split("/")
        cur: Any = root_schema
        for p in parts:
            cur = cur[p]
        return cur
    if ref in registry:
        return registry[ref]
    raise KeyError(f"Unresolved $ref: {ref}")


def validate_instance(
    instance: Any,
    schema: dict[str, Any],
    root_schema: dict[str, Any],
    registry: dict[str, dict[str, Any]],
    path: str = "$",
) -> list[str]:
    errors: list[str] = []

    if "$ref" in schema:
        target = resolve_ref(schema["$ref"], root_schema, registry)
        errors.extend(validate_instance(instance, target, root_schema, registry, path))
        return errors

    if "const" in schema:
        if instance != schema["const"] or type(instance) is not type(schema["const"]):
            errors.append(f"{path}: expected const {schema['const']!r}, got {instance!r}")

    if "enum" in schema:
        matched = any(instance == opt and type(instance) is type(opt) for opt in schema["enum"])
        if not matched:
            errors.append(f"{path}: value {instance!r} not in enum {schema['enum']!r}")

    if "type" in schema:
        allowed = schema["type"] if isinstance(schema["type"], list) else [schema["type"]]
        ok = False
        for t in allowed:
            if t == "null" and instance is None:
                ok = True
            elif t == "boolean" and isinstance(instance, bool):
                ok = True
            elif t == "integer" and _is_int(instance):
                ok = True
            elif t == "number" and _is_number(instance):
                ok = True
            elif t == "string" and isinstance(instance, str):
                ok = True
            elif t == "array" and isinstance(instance, list):
                ok = True
            elif t == "object" and isinstance(instance, dict):
                ok = True
        if not ok:
            errors.append(f"{path}: expected type {allowed}, got {type(instance).__name__}")
            return errors

    if isinstance(instance, str):
        if "minLength" in schema and len(instance) < schema["minLength"]:
            errors.append(f"{path}: length {len(instance)} < minLength {schema['minLength']}")
        if "maxLength" in schema and len(instance) > schema["maxLength"]:
            errors.append(f"{path}: length {len(instance)} > maxLength {schema['maxLength']}")
        if "pattern" in schema and re.search(schema["pattern"], instance) is None:
            errors.append(f"{path}: {instance!r} does not match pattern {schema['pattern']!r}")
        if schema.get("format") == "date-time" and not _is_datetime(instance):
            errors.append(f"{path}: {instance!r} is not a valid RFC3339 date-time")

    if _is_number(instance):
        if "minimum" in schema and instance < schema["minimum"]:
            errors.append(f"{path}: {instance} < minimum {schema['minimum']}")
        if "maximum" in schema and instance > schema["maximum"]:
            errors.append(f"{path}: {instance} > maximum {schema['maximum']}")

    if isinstance(instance, list):
        if "minItems" in schema and len(instance) < schema["minItems"]:
            errors.append(f"{path}: len {len(instance)} < minItems {schema['minItems']}")
        if schema.get("uniqueItems"):
            seen = []
            for item in instance:
                if item in seen:
                    errors.append(f"{path}: duplicate item {item!r} violates uniqueItems")
                    break
                seen.append(item)
        if "items" in schema:
            for idx, item in enumerate(instance):
                errors.extend(validate_instance(item, schema["items"], root_schema, registry, f"{path}[{idx}]"))

    if isinstance(instance, dict):
        if "minProperties" in schema and len(instance) < schema["minProperties"]:
            errors.append(f"{path}: property count {len(instance)} < minProperties {schema['minProperties']}")
        for req in schema.get("required", []):
            if req not in instance:
                errors.append(f"{path}: missing required property {req!r}")
        props = schema.get("properties", {})
        addl = schema.get("additionalProperties", True)
        for k, v in instance.items():
            if k in props:
                errors.extend(validate_instance(v, props[k], root_schema, registry, f"{path}.{k}"))
            else:
                if addl is False:
                    errors.append(f"{path}: unexpected additional property {k!r}")
                elif isinstance(addl, dict):
                    errors.extend(validate_instance(v, addl, root_schema, registry, f"{path}.{k}"))

    for sub in schema.get("allOf", []):
        if "if" in sub:
            cond_errs = validate_instance(instance, sub["if"], root_schema, registry, path)
            if not cond_errs and "then" in sub:
                errors.extend(validate_instance(instance, sub["then"], root_schema, registry, path))
        else:
            errors.extend(validate_instance(instance, sub, root_schema, registry, path))

    return errors


def validate_registry_semantics(doc: dict[str, Any]) -> list[str]:
    errors: list[str] = []
    actions = doc.get("actions")
    if not isinstance(actions, list) or not actions:
        return ["$.actions: must be a non-empty list"]

    seen_ids: set[str] = set()
    mcp_tool_access: dict[str, set[str]] = {}
    gui_tool_access: dict[str, set[str]] = {}
    proposal_access: dict[str, set[str]] = {}
    repair_access: dict[str, set[str]] = {}

    for idx, act in enumerate(actions):
        aid = act.get("action_id", f"<index {idx}>")
        if aid in seen_ids:
            errors.append(f"$.actions[{idx}]: duplicate action_id {aid!r}")
        seen_ids.add(aid)

        access = act.get("access")
        conf = act.get("confirmation_policy")
        risk = act.get("risk_level")
        if access == "read":
            if conf != "none":
                errors.append(f"{aid}: read action must have confirmation_policy='none', got {conf!r}")
            if risk != "L1":
                errors.append(f"{aid}: read action must have risk_level='L1', got {risk!r}")
        elif access in ("write", "hybrid"):
            if conf == "none":
                errors.append(f"{aid}: {access} action must not have confirmation_policy='none'")

        param_props = act.get("param_schema", {}).get("properties", {})
        for field in act.get("condition_order", []):
            if field not in param_props:
                errors.append(f"{aid}: condition_order field {field!r} missing from param_schema.properties")

        legacy = act.get("legacy_mappings", {})
        for tool in legacy.get("mcp_tools", []):
            mcp_tool_access.setdefault(tool, set()).add(access)
        for br in legacy.get("mcp_branches", []):
            mcp_tool_access.setdefault(br["tool"], set()).add(access)
        for tool in legacy.get("gui_tools", []):
            gui_tool_access.setdefault(tool, set()).add(access)
        for pk in legacy.get("proposal_kinds", []):
            proposal_access.setdefault(pk, set()).add(access)
        for ra in legacy.get("repair_actions", []):
            repair_access.setdefault(ra, set()).add(access)

    for tool, accs in mcp_tool_access.items():
        if len(accs) > 1 and accs != {"read", "write"}:
            errors.append(f"legacy mcp tool {tool!r} has conflicting access {sorted(accs)}")
    for tool, accs in gui_tool_access.items():
        if len(accs) > 1 and accs != {"read", "write"}:
            errors.append(f"legacy gui tool {tool!r} has conflicting access {sorted(accs)}")
    for pk, accs in proposal_access.items():
        if len(accs) > 1:
            errors.append(f"legacy proposal kind {pk!r} has conflicting access {sorted(accs)}")
    for ra, accs in repair_access.items():
        if len(accs) > 1:
            errors.append(f"legacy repair action {ra!r} has conflicting access {sorted(accs)}")

    return errors


def extract_agent_mcp_tools(agent_dir: Path) -> tuple[set[str], set[str]]:
    localapi = agent_dir / "mynetd" / "localapi"
    api_go = (localapi / "mcp_api.go").read_text(encoding="utf-8")

    # Extract mcpMutatingTools map entries
    mut_block = re.search(r"var mcpMutatingTools = map\[string\]bool\{(.*?)\n\}", api_go, re.S)
    if not mut_block:
        raise RuntimeError("Failed to locate mcpMutatingTools in mcp_api.go")
    mutating = set(re.findall(r'"([a-z0-9_]+)"\s*:\s*true', mut_block.group(1)))

    # Extract all tool names from mcpToolShortTitles + networkSpecs + mcpToolDefinitions
    short_block = re.search(r"var mcpToolShortTitles = map\[string\]string\{(.*?)\n\}", api_go, re.S)
    if not short_block:
        raise RuntimeError("Failed to locate mcpToolShortTitles in mcp_api.go")
    tools = set(re.findall(r'"([a-z0-9_]+)"\s*:\s*"[^"]+"', short_block.group(1)))

    tasks_go = (localapi / "mcp_tasks.go").read_text(encoding="utf-8")
    specs_block = re.search(r"var networkSpecs = \[\]networkSpec\{(.*?)\n\}", tasks_go, re.S)
    if not specs_block:
        raise RuntimeError("Failed to locate networkSpecs in mcp_tasks.go")
    for m in re.finditer(r'\{"([a-z0-9_]+)",\s*"([^"]+)"', specs_block.group(1)):
        tools.add(m.group(1))

    return tools, mutating


def extract_gui_inventory(gui_dir: Path) -> tuple[set[str], set[str], set[str], set[str]]:
    bridge = (gui_dir / "src" / "services" / "ai" / "localToolBridge.ts").read_text(encoding="utf-8")
    proposals = (gui_dir / "src" / "services" / "ai" / "actionProposals.ts").read_text(encoding="utf-8")
    repair = (gui_dir / "src" / "services" / "local" / "repairActions.ts").read_text(encoding="utf-8")

    # Extract RAW_LOCAL_BYO_TOOLS names
    raw_tools = set(re.findall(r"name:\s*'([a-z][a-z0-9_]*)'", bridge))

    # Extract NETWORK_TOOL_NAMES set from localToolBridge.ts
    net_block = re.search(r"const NETWORK_TOOL_NAMES = new Set\(\[(.*?)\]\)", bridge, re.S)
    net_tools = set(re.findall(r"'([a-z][a-z0-9_]*)'", net_block.group(1))) if net_block else set()

    # Extract ActionProposalKind union members
    kind_block = re.search(r"export type ActionProposalKind\s*=(.*?)\n\n", proposals, re.S)
    if not kind_block:
        raise RuntimeError("Failed to locate ActionProposalKind in actionProposals.ts")
    proposal_kinds = set(re.findall(r"\|\s*'([a-z][a-z0-9_]*)'", kind_block.group(1)))

    # Extract REPAIR_ACTIONS ids
    repair_ids = set(re.findall(r"id:\s*'([a-z][a-z0-9_-]*)'", repair))

    return raw_tools | net_tools, proposal_kinds, repair_ids, raw_tools


def check_write_classification(
    registry_doc: dict[str, Any],
    agent_tools: set[str],
    agent_mutating: set[str],
    gui_tools: set[str],
    proposal_kinds: set[str],
    repair_ids: set[str],
) -> list[str]:
    errors: list[str] = []
    actions = registry_doc.get("actions", [])

    mcp_access: dict[str, set[str]] = {}
    gui_access: dict[str, set[str]] = {}
    proposal_access: dict[str, set[str]] = {}
    repair_access: dict[str, set[str]] = {}

    seen = set()
    for act in actions:
        aid = act.get("action_id")
        if aid in seen:
            errors.append(f"CI FAIL: duplicate action_id {aid}")
        seen.add(aid)
        access = act.get("access")
        conf = act.get("confirmation_policy")
        legacy = act.get("legacy_mappings", {})
        for t in legacy.get("mcp_tools", []):
            mcp_access.setdefault(t, set()).add(access)
            if access in ("write", "hybrid") and conf == "none":
                errors.append(f"CI FAIL: mutating MCP tool {t!r} has confirmation_policy='none'")
        for br in legacy.get("mcp_branches", []):
            mcp_access.setdefault(br["tool"], set()).add(access)
        for t in legacy.get("gui_tools", []):
            gui_access.setdefault(t, set()).add(access)
        for pk in legacy.get("proposal_kinds", []):
            proposal_access.setdefault(pk, set()).add(access)
        for ra in legacy.get("repair_actions", []):
            repair_access.setdefault(ra, set()).add(access)

    # 1. Every agent MCP tool must be classified
    for tool in sorted(agent_tools):
        if tool not in mcp_access:
            errors.append(f"CI FAIL: MCP tool {tool!r} is unclassified in action-registry.json")
    # 2. Every mutating MCP tool must map to write or hybrid
    for tool in sorted(agent_mutating):
        accs = mcp_access.get(tool, set())
        if not (accs & {"write", "hybrid"}):
            errors.append(
                f"CI FAIL: mutating MCP tool {tool!r} is not classified as write/hybrid (got {sorted(accs)})"
            )
    # 3. Every read-only MCP tool must map to read
    for tool in sorted(agent_tools - agent_mutating):
        accs = mcp_access.get(tool, set())
        if accs != {"read"}:
            errors.append(
                f"CI FAIL: read-only MCP tool {tool!r} must be classified as read (got {sorted(accs)})"
            )
    # 4. Every GUI tool must be classified (in gui_tools or mcp_tools)
    for tool in sorted(gui_tools):
        if tool not in gui_access and tool not in mcp_access:
            errors.append(f"CI FAIL: GUI tool {tool!r} is unclassified in action-registry.json")
        if tool in agent_mutating and tool in gui_access and "read" in gui_access[tool]:
            errors.append(f"CI FAIL: GUI demotes mutating tool {tool!r}")
    # 5. Every proposal kind must map to write/hybrid
    for pk in sorted(proposal_kinds):
        accs = proposal_access.get(pk, set())
        if not (accs & {"write", "hybrid"}):
            errors.append(f"CI FAIL: proposal kind {pk!r} is unclassified or non-write (got {sorted(accs)})")
    # 6. Every repair action must be classified
    for ra in sorted(repair_ids):
        if ra not in repair_access:
            errors.append(f"CI FAIL: repair action {ra!r} is unclassified in action-registry.json")

    for repair in repair_ids - {"check", "parity", "status"}:
        if repair_access.get(repair) != {"write"}:
            errors.append(f"CI FAIL: repair {repair} must be write")
    return errors


def check_cloud_tools(api_dir: Path, gui_dir: Path, canonical: dict) -> list[str]:
    """Check the user-facing provider, admission list, UI and proposal executors together."""
    provider = (api_dir / "app/Providers/AiToolServiceProvider.php").read_text()
    config = (api_dir / "config/user-ai.php").read_text()
    tool = (api_dir / "app/Services/Ai/Tools/MyNetProposeActionTool.php").read_text()
    gui = gui_dir / "src/services/ai"
    labels = (gui / "assistantSessionController.ts").read_text()
    executor = (gui / "actionProposals.ts").read_text()
    tools = set(re.findall(r"'(mynet_user_\w+)'\s*=>\s*\[", provider))
    errors = []
    for name, actual in [
        ("admission", set(re.findall(r"'(mynet_user_\w+)'\s*=>\s*'authenticated'", config))),
        ("progress", set(re.findall(r"'(mynet_user_\w+)'\s*=>\s*\[", config))),
        ("GUI labels", set(re.findall(r"^\s*(mynet_user_\w+):", labels, re.M))),
    ]:
        if not tools or actual != tools:
            errors.append(f"Cloud tool mismatch in {name}: {sorted(tools ^ actual)}")
    kinds = set(re.findall(r"'([a-z_]+)'", tool.split("const ALLOWED_KINDS = [", 1)[1].split("];", 1)[0]))
    mapped = [k for a in canonical["actions"] if a["scope"] == "cloud" and a["access"] == "write"
              for k in a["legacy_mappings"].get("proposal_kinds", [])]
    if not kinds or set(mapped) != kinds or len(mapped) != len(kinds):
        errors.append(f"Cloud proposal mapping mismatch: {sorted(kinds ^ set(mapped))}")
    for kind in kinds:
        if f"case '{kind}':" not in executor or f"| '{kind}'" not in executor:
            errors.append(f"GUI missing proposal executor: {kind}")
    return errors


def main() -> int:
    registry: dict[str, dict[str, Any]] = {}
    schemas: dict[str, dict[str, Any]] = {}
    schema_names = [
        "assistant-session-v1",
        "action-definition-v1",
        "interaction-step-v1",
        "operation-v1",
        "action-registry-v1",
    ]
    for name in schema_names:
        path = SCHEMAS_DIR / f"{name}.schema.json"
        schema = json.loads(path.read_text(encoding="utf-8"))
        if schema.get("$schema") != "https://json-schema.org/draft/2020-12/schema":
            raise ValueError(f"{name}: unexpected $schema")
        if "$id" not in schema:
            raise ValueError(f"{name}: missing $id")
        registry[schema["$id"]] = schema
        schemas[name] = schema

    # 1. Validate valid fixtures
    valid_dir = HERE / "valid"
    valid_files = sorted(valid_dir.glob("*.json"))
    if not valid_files:
        raise ValueError("No valid fixtures found")
    for sample in valid_files:
        prefix = sample.name.split("-")[0]
        schema_key = {
            "assistant": "assistant-session-v1",
            "action": "action-definition-v1" if sample.name.startswith("action-definition") else "action-registry-v1",
            "interaction": "interaction-step-v1",
            "operation": "operation-v1",
        }[prefix]
        doc = json.loads(sample.read_text(encoding="utf-8"))
        errs = validate_instance(doc, schemas[schema_key], schemas[schema_key], registry)
        if errs:
            raise ValueError(f"Valid fixture {sample.name} failed {schema_key}: {errs}")
        if schema_key == "action-registry-v1":
            sem_errs = validate_registry_semantics(doc)
            if sem_errs:
                raise ValueError(f"Valid registry fixture {sample.name} failed semantics: {sem_errs}")
        print(f"  [valid]   {sample.name} -> OK")

    # 2. Validate invalid fixtures MUST fail (schema-invalid vs CI-gate-invalid)
    invalid_dir = HERE / "invalid"
    invalid_files = sorted(invalid_dir.glob("*.json"))
    if not invalid_files:
        raise ValueError("No invalid fixtures found")
    for sample in invalid_files:
        prefix = sample.name.split("-")[0]
        schema_key = {
            "assistant": "assistant-session-v1",
            "action": "action-definition-v1" if sample.name.startswith("action-definition") else "action-registry-v1",
            "interaction": "interaction-step-v1",
            "operation": "operation-v1",
        }[prefix]
        doc = json.loads(sample.read_text(encoding="utf-8"))
        if sample.name == "action-registry-unclassified-write.json":
            continue
        errs = validate_instance(doc, schemas[schema_key], schemas[schema_key], registry)
        if not errs:
            raise ValueError(f"Invalid fixture {sample.name} unexpectedly PASSED {schema_key}!")
        print(f"  [invalid] {sample.name} -> REJECTED ({errs[0]})")

    # 3. Validate canonical action-registry.json
    canonical_path = SCHEMAS_DIR / "action-registry.json"
    canonical = json.loads(canonical_path.read_text(encoding="utf-8"))
    errs = validate_instance(canonical, schemas["action-registry-v1"], schemas["action-registry-v1"], registry)
    if errs:
        raise ValueError(f"Canonical action-registry.json failed schema: {errs[:5]}")
    sem_errs = validate_registry_semantics(canonical)
    if sem_errs:
        raise ValueError(f"Canonical action-registry.json failed semantics: {sem_errs[:5]}")
    print(f"  [ssot]    action-registry.json ({len(canonical['actions'])} actions) -> OK")

    # 4. Cross-repo write classification CI gate
    agent_dir = WORKSPACE_ROOT / "mynet_agent"
    gui_dir = WORKSPACE_ROOT / "mynet_gui"
    agent_tools, agent_mutating = extract_agent_mcp_tools(agent_dir)
    gui_tools, proposal_kinds, repair_ids, _ = extract_gui_inventory(gui_dir)

    ci_errs = check_write_classification(
        canonical, agent_tools, agent_mutating, gui_tools, proposal_kinds, repair_ids
    )
    for client, file, constant in [
        ("Agent", agent_dir / "mynetd/localapi/mcp_action_registry.go", "mcpActionRegistryVersion"),
        ("GUI", gui_dir / "src/services/ai/actionRegistry.ts", "ACTION_REGISTRY_VERSION"),
    ]:
        match = re.search(constant + r"""\s*=\s*['"]([^'"]+)['"]""", file.read_text())
        if not match or match[1] != canonical["registry_version"]:
            ci_errs.append(f"{client} registry version differs from CTL")
    ci_errs.extend(check_cloud_tools(WORKSPACE_ROOT / "mynet_api", gui_dir, canonical))
    if ci_errs:
        for e in ci_errs:
            print(f"  ✗ {e}", file=sys.stderr)
        return 1

    from project_actions import verify
    sync_errs = verify(canonical)
    if sync_errs:
        for e in sync_errs:
            print(f"  ✗ {e}", file=sys.stderr)
        return 1

    print(
        f"  [ci-gate] agent MCP={len(agent_tools)} (mutating={len(agent_mutating)}), "
        f"GUI tools={len(gui_tools)}, proposals={len(proposal_kinds)}, repairs={len(repair_ids)} -> ALL CLASSIFIED"
    )

    # 5. Negative mutation self-tests: prove CI MUST fail when a write tool is unclassified
    mutated_missing = copy.deepcopy(canonical)
    mutated_missing["actions"] = [
        a for a in mutated_missing["actions"] if a["action_id"] != "local.accel.toggle"
    ]
    mut_errs = check_write_classification(
        mutated_missing, agent_tools, agent_mutating, gui_tools, proposal_kinds, repair_ids
    )
    if not any("set_local_acceleration" in e for e in mut_errs):
        raise ValueError("Negative self-test failed: removing write action did not trigger CI failure")

    mutation = json.loads((invalid_dir / "action-registry-unclassified-write.json").read_text(encoding="utf-8"))["actions"][0]
    mutated_downgraded = copy.deepcopy(canonical)
    mutated_downgraded["actions"] = [mutation if a["action_id"] == mutation["action_id"] else a
                                      for a in canonical["actions"]]
    mut_errs2 = check_write_classification(
        mutated_downgraded, agent_tools, agent_mutating, gui_tools, proposal_kinds, repair_ids
    )
    if not any("set_local_acceleration" in e for e in mut_errs2):
        raise ValueError("Negative self-test failed: downgrading write tool to read did not trigger CI failure")
    print(f"  [invalid] action-registry-unclassified-write.json -> CI REJECTED ({mut_errs2[0]})")

    print("  [self-test] unclassified write mutation -> CI FAILED AS REQUIRED")
    print("ALL AS03 CONTRACT CHECKS PASSED")
    return 0


if __name__ == "__main__":
    sys.exit(main())
