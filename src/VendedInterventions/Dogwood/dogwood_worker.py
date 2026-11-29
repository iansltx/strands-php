"""Trusted bridge to Dogwood's native policy evaluator and temporal log."""

import datetime
import importlib.metadata
import json
import re
import sys
import time


MAX_FRAME = 16 * 1024 * 1024


def input_schema(spec):
    schema = spec.get("inputSchema") or {}
    return schema.get("json", schema)


def without_enum(value):
    if isinstance(value, dict):
        return {k: without_enum(v) for k, v in value.items() if k != "enum" or not isinstance(v, list)}
    if isinstance(value, list):
        return [without_enum(item) for item in value]
    return value


def generated_schema(tools, namespace, dogwood):
    schema = dogwood.mcp_to_cedar_schema(without_enum(tools))
    if schema.count("entity Gateway;") != 1 or "resource: [Gateway]" not in schema:
        raise ValueError("The Dogwood generator returned an unsupported resource definition.")
    schema = schema.replace("entity Gateway;", "entity Resource;").replace("resource: [Gateway]", "resource: [Resource]")
    for spec in tools:
        if input_schema(spec).get("required"):
            continue
        name = spec["name"]
        schema, count = re.subn(rf"\binput: {re.escape(name)}Input(?=[,\s])", f"input?: {name}Input", schema)
        if count != 1:
            raise ValueError(f"The Dogwood schema did not declare one input group for {name}.")
    if namespace == "Drupe":
        return schema
    declaration = "namespace Drupe {"
    if schema.count(declaration) != 1:
        raise ValueError("The Dogwood generator returned an unsupported namespace.")
    schema = schema.replace("Drupe::", f"{namespace}::" if namespace else "")
    if namespace:
        return schema.replace(declaration, f"namespace {namespace} {{", 1)
    return re.sub(r"\}\s*$", "", schema.replace(declaration, "", 1))


def declares_decimal(schema):
    return isinstance(schema, dict) and (
        schema.get("type") == "number" or (schema.get("type") == "array" and declares_decimal(schema.get("items")))
    )


def widen(value):
    if type(value) is int:
        return float(value)
    if isinstance(value, list):
        return [widen(entry) for entry in value]
    return value


class Worker:
    def __init__(self):
        self.authorizer = None

    def initialize(self, config):
        try:
            version = importlib.metadata.version("dogwood-aws")
        except importlib.metadata.PackageNotFoundError:
            version = ""
        if version != "1.2.0":
            raise RuntimeError("Install dogwood-aws==1.2.0 in the Dogwood worker's Python environment.")
        import dogwood

        policies = config["policies"]
        tools = config["tools"]
        schema = config.get("schema")
        self.decimals = {}
        if schema is None:
            schema = generated_schema(tools, config.get("namespace"), dogwood)
            self.decimals = {
                tool["name"]: {name for name, spec in (input_schema(tool).get("properties") or {}).items() if declares_decimal(spec)}
                for tool in tools
            }
        errors = dogwood.validate(policies, schema)["errors"]
        if errors:
            raise ValueError("Dogwood policy validation failed: " + ", ".join(error["message"] for error in errors))
        authorizer = dogwood.DogwoodAuthorizer(policies, schema)
        definitions = json.loads(dogwood.lower(policies, schema)["cedar_schema_json"])
        self.groups = {
            name: set(definition.get("appliesTo", {}).get("context", {}).get("attributes", {}))
            for namespace in definitions.values() for name, definition in namespace.get("actions", {}).items()
        }
        actions = authorizer.actions
        self.actions = {action.rsplit("Action::", 1)[1].strip('"'): action for action in actions}
        prefix = actions[0].rsplit('Action::', 1)[0] if actions else ''
        enriched = [name for name, groups in self.groups.items() if "session" in groups]
        missing = [name for name, groups in self.groups.items() if "input" in groups and "session" not in groups]
        if config["enrich"] and missing:
            raise ValueError("The Dogwood action schema must define session context for " + ", ".join(sorted(missing)))
        self.resource = {"type": prefix + "Resource", "id": "agent"}
        self.entities = config["entities"]
        self.authorizer = authorizer
        return {"principalType": prefix + "User", "actions": list(self.actions), "enrichedActions": enriched}

    def dispatch(self, payload):
        kind = payload["operation"]
        if kind == "initialize" and self.authorizer is None:
            return self.initialize(payload)
        if self.authorizer is None:
            raise RuntimeError("The Dogwood worker has not been initialized.")
        if kind == "reset":
            self.authorizer.reset()
            return {}
        if kind not in ("request", "response", "error"):
            raise ValueError("Unknown Dogwood operation.")
        if kind != "request" and kind not in self.authorizer.event_kinds:
            return {}

        tool = payload["tool"]
        action = self.actions[tool]
        timestamp = max(int(time.time()), self.authorizer.last_timestamp or 0)
        groups = self.groups.get(tool, set())
        decimals = self.decimals.get(tool, set())
        arguments = {name: widen(value) if name in decimals else value for name, value in payload["input"].items()}
        context = {}
        if "input" in groups:
            context["input"] = arguments
        if "system" in groups:
            now = datetime.datetime.fromtimestamp(timestamp, datetime.timezone.utc).strftime("%Y-%m-%dT%H:%M:%SZ")
            context["system"] = {"now": {"__extn": {"fn": "datetime", "arg": now}}}
        if "session" in groups and payload.get("session") is not None:
            context["session"] = payload["session"]

        decision = self.authorizer.is_authorized({
            "action": action, "kind": kind, "timestamp": timestamp, "principal": payload["principal"],
            "resource": self.resource, "logged": {"input": arguments}, "context": context, "entities": self.entities,
        })
        if kind != "request" or (decision is not None and decision["allowed"]):
            return {"allowed": True}
        if decision is None:
            return {"allowed": False, "denial": "The Dogwood engine returned no authorization decision."}
        errors = decision["errors"]
        rules = ", ".join(str(rule) for rule in decision["determining_rules"])
        reason = "Dogwood evaluation failed: " + ", ".join(errors) if errors else "Access denied by Dogwood policy"
        if rules and not errors:
            reason += " (rule " + rules + ")"
        return {"allowed": False, "denial": reason}


if __name__ == "__main__":
    worker = Worker()
    while frame := sys.stdin.buffer.readline(MAX_FRAME + 2):
        if len(frame) > MAX_FRAME + 1 or not frame.endswith(b"\n"):
            break
        try:
            reply = {"ok": True, **worker.dispatch(json.loads(frame))}
        except Exception as error:
            reply = {"ok": False, "error": str(error)[:8192]}
        encoded = json.dumps(reply, separators=(",", ":"), ensure_ascii=True).encode("utf-8")
        if len(encoded) > MAX_FRAME:
            break
        sys.stdout.buffer.write(encoded + b"\n")
        sys.stdout.buffer.flush()
