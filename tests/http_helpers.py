"""Wait for the PHP router itself, including when running through a published Docker port."""
import http.client
import time


def wait_for_router(proc, port):
    for _ in range(80):
        if proc.poll() is not None:
            raise RuntimeError("PHP exited before serving HTTP")
        connection = http.client.HTTPConnection("127.0.0.1", port, timeout=0.5)
        try:
            connection.request("GET", "/manifest.json")
            response = connection.getresponse()
            if response.status == 200 and response.read():
                return
        except (OSError, http.client.HTTPException):
            pass
        finally:
            connection.close()
        time.sleep(0.05)
    raise TimeoutError("PHP router did not become ready")
