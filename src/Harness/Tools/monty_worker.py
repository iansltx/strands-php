"""Trusted bridge between PHP tool callbacks and pydantic-monty's isolated VM."""

import asyncio
import contextlib
import importlib.metadata
import json
import sys


VERSION = "0.0.23"
FRAME_BYTES = 16 * 1024 * 1024
MAX_CHARS = 200_000
LIMITS = {"max_duration_secs": 60.0, "max_memory": 256 * 1024 * 1024, "max_suspensions": 1_000}


def send(message):
    data = json.dumps(message, ensure_ascii=False, allow_nan=False).encode("utf-8")
    if len(data) > FRAME_BYTES:
        raise ValueError("The Monty bridge message exceeds the size limit.")
    sys.stdout.buffer.write(data + b"\n")
    sys.stdout.buffer.flush()


async def read():
    data = await asyncio.to_thread(sys.stdin.buffer.readline, FRAME_BYTES + 2)
    if not data:
        return None
    if len(data) > FRAME_BYTES + 1 or not data.endswith(b"\n"):
        raise ValueError("The Monty bridge received an oversized or truncated frame.")
    return json.loads(data)


def capped(text, limit=MAX_CHARS):
    if len(text) <= limit:
        return text.strip()
    return text[:limit].strip() + f"\n[output truncated at {limit} characters]"


async def execute(request):
    if importlib.metadata.version("pydantic-monty") != VERSION:
        raise RuntimeError(f"The programmatic tool caller requires pydantic-monty=={VERSION}.")
    from pydantic_monty import AsyncMonty, MontyError, MontyRuntimeError, MontySyntaxError

    issued = 0
    pending = {}
    slots = asyncio.Semaphore(10)
    output = []
    size = 0

    def printed(_stream, text):
        nonlocal size
        room = MAX_CHARS + 1 - size
        if room > 0:
            chunk = text[:room]
            output.append(chunk)
            size += len(chunk)

    async def host_results():
        while (message := await read()) is not None:
            identifier = message.get("id")
            if message.get("type") != "tool_result" or type(identifier) is not int or not 1 <= identifier <= issued:
                raise ValueError("The Monty bridge received an unexpected tool result.")
            future = pending.pop(identifier, None)
            if future is None or future.done():
                continue
            if message.get("ok") is True:
                future.set_result(message.get("value"))
            else:
                future.set_exception(RuntimeError(message.get("error", "The tool call failed.")))
        raise EOFError("The PHP tool caller closed its input.")

    def external(name):
        async def call(*args, **kwargs):
            nonlocal issued
            if args:
                raise TypeError(f"{name}() takes keyword arguments only.")
            async with slots:
                issued += 1
                identifier = issued
                future = asyncio.get_running_loop().create_future()
                pending[identifier] = future
                try:
                    send({"type": "tool_call", "id": identifier, "tool": name, "args": kwargs})
                    return await future
                finally:
                    pending.pop(identifier, None)
        return call

    async def guest():
        async with AsyncMonty(min_processes=1, max_processes=1) as pool:
            async with pool.checkout(script_name="<programmatic_tool_caller>", limits=LIMITS) as session:
                await session.feed_run(
                    request["code"], external_lookup={name: external(name) for name in request["tools"]},
                    print_callback=printed,
                )

    receiver = asyncio.create_task(host_results())
    run = asyncio.create_task(guest())
    try:
        done, _ = await asyncio.wait((receiver, run), return_when=asyncio.FIRST_COMPLETED)
        if receiver in done:
            await receiver
        await run
        send({"type": "result", "ok": True, "text": capped("".join(output)) or "(no output)"})
    except MontySyntaxError as error:
        send({"type": "result", "ok": False, "text": capped("Syntax error:\n" + error.display())})
    except MontyError as error:
        detail = error.display() if isinstance(error, MontyRuntimeError) else str(error)
        raw = "".join(output)
        error_text = capped("Execution error:\n" + detail, max(MAX_CHARS - len(raw), MAX_CHARS // 2))
        raw = capped(raw, max(0, MAX_CHARS - len(error_text)))
        send({"type": "result", "ok": False, "text": (raw + "\n\n" if raw else "") + error_text})
    finally:
        for task in (run, receiver):
            task.cancel()
        await asyncio.gather(run, receiver, return_exceptions=True)


async def main():
    try:
        request = await read()
        if request is not None:
            await execute(request)
    except importlib.metadata.PackageNotFoundError:
        send({"type": "result", "ok": False, "text": f"Install pydantic-monty=={VERSION} in the programmatic tool caller's Python environment."})
    except EOFError:
        return
    except Exception as error:
        with contextlib.suppress(BrokenPipeError):
            send({"type": "result", "ok": False, "text": capped(f"Execution error: {error}")})


if __name__ == "__main__":
    asyncio.run(main())
