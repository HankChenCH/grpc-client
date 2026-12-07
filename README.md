# hyperf/grpc-client

A GRPC Client for Hyperf.

Released under the MIT license — see [LICENSE](LICENSE) for the full text.

## Runtime Requirements

- PHP >= 8.2 (`require` in [composer.json](composer.json)).
- Swoole >= 4.8.14 (`suggest` in [composer.json](composer.json)).

Swoole versions before 4.8.14 predate swoole-src PR
[#5005](https://github.com/swoole/swoole-src/pull/5005) ("Adjust http2 default
setting values"): the default HTTP/2 initial flow-control window did not fit
gRPC servers, which only accept window updates of 64KB or less — after 64KB
of a response the server stops sending, no END_STREAM ever arrives, and the
client reports "No response" (blank). 4.8.14 and later ship the fixed default
window of 65535 bytes, so unary responses larger than 64KB (>100 repeated
entries, for example) are delivered completely. Root-cause analysis and
evidence chain: research report 20261206-00ff
(`docs/research/need20261206-bedf-20261206-00ff-grpc-large-message-blank-root-cause.md`).
