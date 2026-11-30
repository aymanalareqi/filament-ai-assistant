"""Run with Python Playwright, Chromium and the package's Composer dependencies installed."""
import os
from pathlib import Path
import socket
import sqlite3
import struct
import subprocess
import tempfile
import zlib

from playwright.sync_api import expect, sync_playwright


def png_chunk(kind, data):
    return struct.pack("!I", len(data)) + kind + data + struct.pack("!I", zlib.crc32(kind + data))


def make_draft(page, url):
    page.goto(url + "/package-test/entries/create")
    page.locator(".fia-launcher").click()
    page.locator(".fia-compose textarea").fill("Prepare a new item")
    page.locator(".fia-send").click()
    review = page.get_by_role("button", name="Review draft", exact=True)
    review.wait_for()
    assert review.count() == 1
    assert review.is_enabled()
    assert not page.get_by_role("link", name="Review draft", exact=True).count()
    return review


def check_plain_review(page, url):
    review = make_draft(page, url)
    original = review.evaluate("button => button.form.dataset.reviewUrl")
    with page.expect_navigation():
        review.click()
    assert page.url == original
    assert not page.locator(".filepond--file-info-main").count()


def check_review(page, url, directory):
    pixels = (b"\0" + bytes([152, 36, 72]) * 24) * 24
    png = (b"\x89PNG\r\n\x1a\n" + png_chunk(b"IHDR", struct.pack("!2I5B", 24, 24, 8, 2, 0, 0, 0))
           + png_chunk(b"IDAT", zlib.compress(pixels)) + png_chunk(b"IEND", b""))
    review = make_draft(page, url)
    original = review.evaluate("button => button.form.dataset.reviewUrl")
    page.locator("summary", has_text="Assign files").click()
    tray = page.locator('[data-assistant-upload="main_image"]')
    # Hold the real temporary upload until we have observed the disabled state.
    held = []
    upload_pattern = "**/upload-file*"
    page.route(upload_pattern, lambda route: held.append(route))
    tray.locator(".filepond--browser").set_input_files({
        "name": "review-fixture.png", "mimeType": "image/png", "buffer": png,
    })
    expect(review).to_be_disabled()
    tray.locator('.filepond--item[data-filepond-item-state="processing"]').wait_for()
    # The first upload request is signed before this intercepted request.
    for _ in range(500):
        if held:
            break
        page.wait_for_timeout(20)
    assert len(held) == 1, held
    held.pop().continue_()
    page.unroute(upload_pattern)
    tray.locator('.filepond--item[data-filepond-item-state="processing-complete"]').wait_for()
    expect(review).to_be_enabled()
    assert tray.locator(".filepond--file-info-main").inner_text() == "review-fixture.png"
    errors = []
    page.on("response", lambda response: errors.append(response.status) if response.status >= 400 else None)
    page.on("requestfailed", lambda request: errors.append(request.url) if "/preview/" in request.url else None)
    document = b"Synthetic private document for FilePond review."
    documents = page.locator('[data-assistant-upload="documents"]')
    documents.locator(".filepond--browser").set_input_files({
        "name": "review-notes.txt", "mimeType": "text/plain", "buffer": document,
    })
    documents.locator('.filepond--item[data-filepond-item-state="processing-complete"]').wait_for()
    with page.expect_navigation():
        review.click()
    assert "assistantDraft=" in page.url and page.url != original
    native = page.locator('.fi-fo-file-upload').first
    native.locator(".filepond--file-info-main", has_text="review-fixture.png").wait_for()
    canvas = native.locator(".filepond--image-preview canvas").first
    canvas.wait_for()
    assert canvas.evaluate("c => [c.width, c.height]") == [24, 24]
    assert canvas.evaluate("c => [...c.getContext('2d').getImageData(12,12,1,1).data]") == [152, 36, 72, 255]
    native_document = page.locator(".fi-fo-file-upload").filter(has=page.locator(".filepond--file-info-main", has_text="review-notes.txt"))
    native_document.locator('.filepond--item[data-filepond-item-state="idle"]').wait_for()
    source = native_document.evaluate("field => Alpine.$data(field).pond.getFiles()[0].source")
    response = page.request.get(source)
    assert response.ok and response.body() == document
    assert response.headers["content-type"] == "application/octet-stream"
    assert response.headers["content-disposition"] == "attachment"
    assert not errors, errors
    assert not (directory / "private" / "documents").exists()
    assert not list((directory / "public-files").rglob("*.png"))
    with sqlite3.connect(directory / "db.sqlite") as db:
        assert db.execute("SELECT COUNT(*) FROM entries").fetchone()[0] == 0


if __name__ == "__main__":
    with tempfile.TemporaryDirectory() as temp, sync_playwright() as playwright:
        directory = Path(temp)
        for name in ["public", "private", "public-files", "sessions"]:
            (directory / name).mkdir()
        (directory / "db.sqlite").touch()
        with socket.socket() as sock:
            sock.bind(("127.0.0.1", 0))
            address = "127.0.0.1:" + str(sock.getsockname()[1])
        url = "http://" + address
        env = dict(os.environ, ASSISTANT_BROWSER_FIXTURE_DIR=temp, ASSISTANT_BROWSER_FIXTURE_URL=url)
        php = os.environ.get("PHP_BINARY", "php")
        router = str(Path(__file__).with_name("attachment_host.php").resolve())
        subprocess.run([php, router], env=env, check=True)
        server = subprocess.Popen([php, "-S", address, router], env=env)
        try:
            browser = playwright.chromium.launch(executable_path=os.environ.get("CHROMIUM_EXECUTABLE"))
            check_plain_review(browser.new_page(), url)
            check_review(browser.new_page(), url, directory)
            browser.close()
            print("One review button opened both the plain draft and the attachment draft; PNG pixels and the document filename appeared before Save.")
        finally:
            server.terminate()
            server.wait()
