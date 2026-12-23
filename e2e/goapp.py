#!/usr/bin/env python3
"""Checks a Laravel Go app with modules: Blog is compiled in, and Payments, in Rust, runs in the companion that
./app module:serve starts. run.sh runs it with the app's settings in the environment, from its own folder, and it
shares the PHP app's Modules folder and statuses file through MODULES_PATH and MODULES_STATUSES.
"""
import os, socket, subprocess, sys, time, urllib.error, urllib.request

APP = os.environ["GO_APP"]
MAIN, RUST = int(os.environ["SERVER_PORT"]), int(os.environ["MODULES_RUST_PORT"])
PHP = int(os.environ["MODULES_PHP_PORT"])
ROOT = f"http://127.0.0.1:{MAIN}"
failed = []


def check(name, ok, detail=""):
    print(("ok    " if ok else "FAIL  ") + name + (f"  [{detail}]" if not ok else ""), flush=True)
    if not ok:
        failed.append(name)


def listens(port):
    try:
        socket.create_connection(("127.0.0.1", port), 1).close()
        return True
    except OSError:
        return False


def wait(condition, seconds=120):
    until = time.time() + seconds
    while not condition() and time.time() < until:
        time.sleep(0.2)
    return condition()


def get(path, root=ROOT):
    try:
        answer = urllib.request.build_opener().open(urllib.request.Request(root + path), timeout=30)
    except urllib.error.HTTPError as error:
        answer = error
    except OSError as error:
        # The app isn't answering: the checks fail, and the log below says why.
        return 0, str(error)
    return answer.status, answer.read().decode("utf-8", "replace")


def app(*arguments):
    return subprocess.run([APP, *arguments], stdout=subprocess.PIPE, stderr=subprocess.STDOUT, text=True)


log = open("go-app.log", "w")
companions = subprocess.Popen([APP, "module:serve"], stdout=log, stderr=subprocess.STDOUT)
server = subprocess.Popen([APP, "serve"], stdout=log, stderr=subprocess.STDOUT)
try:
    check("module:serve starts the Rust companion", wait(lambda: listens(RUST)))
    check("module:serve starts the PHP companion", wait(lambda: listens(PHP)))
    check("the Go app starts", wait(lambda: listens(MAIN)))

    status, body = get("/blog")
    check("Blog, compiled in, answers", status == 200, f"{status} {body[:200]}")
    status, body = get("/payments")
    check("Payments, in Rust, answers at the Go app's address", status == 200 and "Payments" in body, f"{status} {body[:200]}")

    listed = app("module:list")
    check("module:list shows both modules, enabled", listed.returncode == 0 and "Payments" in listed.stdout and "Blog" in listed.stdout
          and "Disabled" not in listed.stdout, listed.stdout[-500:])

    disabled = app("module:disable", "Payments")
    check("module:disable pauses the module's queue in its companion", disabled.returncode == 0 and "payments" in disabled.stdout.lower(), disabled.stdout[-500:])
    status, _ = get("/payments")
    check("a disabled module answers 404 at once", status == 404, str(status))
    disabled = app("module:disable", "Blog")
    check("module:disable pauses the queue of a module compiled in", disabled.returncode == 0, disabled.stdout[-500:])
    status, _ = get("/blog")
    check("a disabled module compiled in answers 404 at once", status == 404, str(status))
    for name in ("Payments", "Blog"):
        enabled = app("module:enable", name)
        check(f"module:enable {name}", enabled.returncode == 0, enabled.stdout[-500:])
    status, _ = get("/payments")
    check("an enabled module answers again", status == 200, str(status))

    executed = app("module:exec", "rust", "--", "module:migration-names")
    check("module:exec runs a command in the companion", executed.returncode == 0 and '"Payments"' in executed.stdout, executed.stdout[-500:])
    migrated = app("module:migrate-status", "Payments", "--json")
    check("module:migrate-status hands a Rust module to its companion", migrated.returncode == 0 and "_table" in migrated.stdout, migrated.stdout[-500:])
    missing = app("module:migrate", "Nothing", "--force")
    check("a module that doesn't exist is an error", missing.returncode != 0, missing.stdout[-300:])

    status, body = get("/shop")
    check("Shop, in PHP, answers at the Go app's address, with its host and scheme", status == 200 and "Shop, in PHP, for 127.0.0.1 over http" in body, f"{status} {body[:300]}")
    status, _ = get("/shop", f"http://127.0.0.1:{PHP}")
    check("the PHP companion refuses a request without the main app's secret", status == 421, str(status))
    rolled = app("module:migrate-rollback", "Shop", "--force")
    check("module:migrate-rollback hands a PHP module to the PHP companion", rolled.returncode == 0, rolled.stdout[-500:])
    migrated = app("module:migrate", "Shop", "--force")
    check("module:migrate hands a PHP module to the PHP companion", migrated.returncode == 0 and "create_products_table" in migrated.stdout, migrated.stdout[-500:])
    disabled = app("module:disable", "Shop")
    check("module:disable pauses a PHP module's queue in the PHP companion", disabled.returncode == 0 and "shop" in disabled.stdout.lower(), disabled.stdout[-500:])
    status, _ = get("/shop")
    check("a disabled PHP module answers 404 at once", status == 404, str(status))
    enabled = app("module:enable", "Shop")
    status, _ = get("/shop")
    check("an enabled PHP module answers again", enabled.returncode == 0 and status == 200, f"{status} {enabled.stdout[-300:]}")
    executed = app("module:exec", "php", "--", "module:list")
    check("module:exec runs a command in the PHP companion", executed.returncode == 0 and "Shop" in executed.stdout, executed.stdout[-500:])
finally:
    server.terminate()
    companions.terminate()
    for process in (server, companions):
        try:
            process.wait(40)
        except subprocess.TimeoutExpired:
            process.kill()

stopped = companions.returncode == 0 and not listens(RUST) and not listens(PHP)
check("module:serve stops its companion when asked to stop", stopped, f"exit {companions.returncode}")
if failed:
    print(open("go-app.log").read()[-3000:])
    sys.exit(f"{len(failed)} Go app checks failed")
print("the Go app with modules works")
