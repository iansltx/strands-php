"""Run the same Cedar engine and schema generator as the upstream SDK."""

import importlib.metadata
import json
import re
import sys


def require(package, version):
    try:
        if importlib.metadata.version(package) == version:
            return
    except importlib.metadata.PackageNotFoundError:
        pass
    raise RuntimeError(f"Install {package}=={version} in the Cedar worker's Python environment.")


def generate_schema(tools, namespace):
    require("cedar-policy-mcp-schema-generator", "0.7.0")
    from cedar_mcp_schema_generator import generate_schema_or_raise

    prefix = namespace or "Agent"
    stub = f"""namespace {prefix} {{
        @mcp_principal entity User;
        @mcp_resource entity Resource;
        @mcp_context("session") type SessionContext = {{ hour_utc: Long, call_count: Long }};
    }}"""
    schema = generate_schema_or_raise(stub, tools, config={"flattenNamespaces": True})["schema"]
    if not schema:
        raise RuntimeError("Cedar schema generation returned an empty schema.")
    if namespace is None:
        schema = re.sub(r"^namespace\s+Agent\s*\{", "", schema)
        schema = re.sub(r"\}\s*$", "", schema).replace("Agent::", "")
    return schema


def run(payload):
    require("cedarpy", "4.12.2")
    import cedarpy

    policies = cedarpy.PolicySet.from_str(payload["policies"])
    schema = payload.get("schema")
    if payload["operation"] == "validate":
        cedarpy.Entities.from_json_str(json.dumps(payload["entities"]))
        generated = not schema and bool(payload["tools"])
        if generated:
            schema = generate_schema(payload["tools"], payload.get("namespace"))
        if schema:
            validation = cedarpy.validate_policies(payload["policies"], schema)
            errors = validation.errors
            if generated:
                errors = [error for error in errors if "unrecognized action" in error.error or "unable to find an applicable action" in error.error]
            if errors:
                raise ValueError("Cedar policy validation failed: " + ", ".join(f"{error.policy_id}: {error.error}" for error in errors))
        return {"ok": True, "schema": schema}
    if payload["operation"] != "authorize":
        raise ValueError("Unknown Cedar operation.")
    result = cedarpy.is_authorized(payload["request"], policies, payload["entities"], schema=schema)
    return {
        "ok": True,
        "allowed": result.allowed,
        "evaluated": result.decision != cedarpy.Decision.NoDecision,
        "policies": list(result.diagnostics.reasons),
        "errors": [getattr(error, "error", str(error)) for error in result.diagnostics.errors],
    }


if __name__ == "__main__":
    try:
        reply = run(json.load(sys.stdin.buffer))
    except Exception as error:
        reply = {"ok": False, "error": str(error)}
    json.dump(reply, sys.stdout)
