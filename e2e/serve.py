#!/usr/bin/env python3
"""Serves a Rust or Go main app and checks its pages: serve.py <name> <port> <companion port> <path>=<text>...

Runs ./app module:serve and ./app serve from the app's folder, with the settings in the environment, waits until the
companion and the app answer, and checks that each path answers 200 with the text in it. Prints the log on a failure.
"""
import socket, subprocess, sys, time, urllib.error, urllib.request

name, main, companion, *pages = sys.argv[1:]
main, companion = int(main), int(companion)
failed = []


def check(what, ok, detail=""):
    print(("ok    " if ok else "FAIL  ") + f"{name}: {what}" + (f"  [{detail}]" if not ok else ""), flush=True)
    if not ok:
        failed.append(what)


def listens(port):
    try:
        socket.create_connection(("127.0.0.1", port), 1).close()
        return True
    except OSError:
        return False


def wait(condition, seconds):
    until = time.time() + seconds
    while not condition() and time.time() < until:
        time.sleep(0.5)
    return condition()


def get(path):
    try:
        answer = urllib.request.urlopen(f"http://127.0.0.1:{main}{path}", timeout=30)
    except urllib.error.HTTPError as error:
        answer = error
    except OSError as error:
        return 0, str(error)
    return answer.status, answer.read().decode("utf-8", "replace")


log = open(f"{name}.log", "w")
companions = subprocess.Popen(["./app", "module:serve"], stdout=log, stderr=subprocess.STDOUT)
server = subprocess.Popen(["./app", "serve"], stdout=log, stderr=subprocess.STDOUT)
try:
    # module:serve builds the companion first.
    check("module:serve builds and starts the companion", wait(lambda: listens(companion), 900))
    check("the app starts", wait(lambda: listens(main), 60))
    for page in pages:
        path, text = page.split("=", 1)
        status, body = get(path)
        check(f"{path} answers", status == 200 and text in body, f"{status} {body[:200]}")
finally:
    for process in (server, companions):
        process.terminate()
    for process in (server, companions):
        try:
            process.wait(45)
        except subprocess.TimeoutExpired:
            process.kill()
    log.close()
    if failed:
        print(open(f"{name}.log").read()[-4000:])

sys.exit(1 if failed else 0)
