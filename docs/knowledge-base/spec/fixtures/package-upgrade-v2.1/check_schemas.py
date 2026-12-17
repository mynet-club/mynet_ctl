"""Run with uv run --with jsonschema python check_schemas.py, without remote resolution."""
import json
from pathlib import Path

from jsonschema import Draft202012Validator
from referencing import Registry, Resource

here = Path(__file__).resolve().parent
registry = Registry()
schemas = {}
for name in ("package-manifest", "package-index", "bundle-manifest"):
    path = here.parents[1] / "schemas" / f"{name}-v2.schema.json"
    schema = json.loads(path.read_bytes())
    Draft202012Validator.check_schema(schema)
    registry = registry.with_resource(schema["$id"], Resource.from_contents(schema))
    schemas[name] = schema

for name, schema in schemas.items():
    validator = Draft202012Validator(schema, registry=registry)
    samples = sorted((here / "valid").glob(f"{name}-*.json"))
    if not samples:
        raise ValueError(f"Missing fixtures for {name}")
    for sample in samples:
        doc = json.loads(sample.read_bytes())
        for error in validator.iter_errors(doc):
            raise ValueError(f"{sample.name} {error.json_path}: {error.message[:180]}")
        if validator.is_valid(dict(doc, schema=99)):
            raise ValueError(f"{name} accepted an unknown schema")
        print(sample.name, "OK")
