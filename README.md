# hyperf/grpc-client

A GRPC Client for Hyperf.

Released under the MIT license — see [LICENSE](LICENSE) for the full text.

## Runtime Requirements

- PHP >= 8.2 (`require` in [composer.json](composer.json)).
- Swoole >= 5.0.3 (`suggest` in [composer.json](composer.json)) — the first
  release carrying swoole#5005 (upstream never published a 4.8.14).

Swoole versions before 5.0.3 predate swoole-src PR
[#5005](https://github.com/swoole/swoole-src/pull/5005) ("Adjust http2 default
setting values", merged 2023-03-10): their default HTTP/2 initial flow-control
window was far larger than what gRPC servers accept — the server rejects a
SETTINGS initial window above 64KB and keeps processing at 64KB, so Swoole,
believing the window to be sufficient, never sends WINDOW_UPDATE, and the
server stops sending after 64KB of a response. No END_STREAM ever arrives and
the client reports "No response" (blank). 5.0.3 and later ship the fixed
default window of 65535 bytes, so unary responses larger than 64KB (>100
repeated entries, for example) are delivered completely. Root-cause analysis
and evidence chain: research report 20261206-00ff
(`docs/research/need20261206-bedf-20261206-00ff-grpc-large-message-blank-root-cause.md`).
