# Horizontal Scaling Guide

> **Horizontal Scaling strategies, performance optimization, and high-load architecture for xNetVN Agent Hub WP.**

---

## 1. Scalability Targets

- Support millions of MCP requests per day from distributed AI Agent systems.
- Ensure response Latency:
  - **p50 < 30ms** for session checks and tool discovery (`discover-abilities`).
  - **p95 < 100ms** for ordinary tool execution (`execute-ability`).
- Stateless Application Tier: Every WordPress web server can scale independently behind a Load Balancer.

---

## 2. Enterprise Cluster Architecture

```
                       [ AI Agent Network ]
                                  │
                                  ▼ (HTTPS)
                      [ Cloudflare / AWS CloudFront ]
                                  │
                                  ▼
                         [ Load Balancer ]
                                  │
             ┌────────────────────┼────────────────────┐
             ▼                    ▼                    ▼
     [ Web Node 1 ]       [ Web Node 2 ]       [ Web Node N ]
     (PHP-FPM WP)         (PHP-FPM WP)         (PHP-FPM WP)
             │                    │                    │
             └────────────────────┼────────────────────┘
                                  │
                     ┌────────────┴────────────┐
                     ▼                         ▼
             [ Redis Cluster ]        [ MySQL Primary / Replica ]
           (Rate Limit & Cache)       - Writes: Master (InnoDB)
                                      - Reads: Read-Replicas
```

---

## 3. Essential Scaling Solutions

### 3.1 Using Redis Cluster for Rate Counters
- By default, without Redis, the plugin uses the `wp_options` table with SQL statements to increment rate counters. This can create an I/O Bottleneck under heavy traffic.
- By enabling Redis Persistent Object Cache:
  - Counter increments (`INCR`) are handled entirely in Redis RAM with microsecond latency.
  - MySQL I/O is reduced, because rate counters stay in Redis. Each authenticated request still reads its key from MySQL.

### 3.2 Write Transaction Optimization and Database Throttling
- **Throttling Last Used updates (`last_used_at`):**
  - The system uses throttling: it writes `last_used_at` to the database at most **1 time every 5 minutes** for each API key.
  - This prevents millions of continuous `UPDATE` statements when an AI Agent calls tools frequently.
- **Batch Audit Inserts:**
  - HTTP requests execute one bulk `INSERT INTO ... VALUES (...), (...)` statement at the shutdown hook. STDIO sessions buffer at most 1,000 audit events and write a full batch of at most 1,000 rows before the next STDIO message or beyond capacity, then execute one bulk `INSERT INTO ... VALUES (...), (...)` at shutdown for the remaining non-empty buffer, including an exactly full 1,000-event batch when no later message arrived; an empty buffer writes no `INSERT`; healthy persistence does not drop STDIO events at capacity; and write-failure handling is unchanged.

### 3.3 Read/Write Splitting
- For high-traffic systems, use solutions such as AWS Aurora MySQL or ProxySQL:
  - Key authentication queries (`SELECT ... FROM *_keys WHERE key_id = ...`) must read from the primary: replication lag would delay a revocation.
  - Key creation and rotation transactions, and audit writes, are routed to the Primary Master.
