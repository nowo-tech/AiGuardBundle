# AI Guard Bundle demos

| Demo | Symfony | PHP | URL |
|---|---|---|---|
| `symfony7` | 7.4 | 8.5 | http://localhost:8290 |
| `symfony8` | 8.1 | 8.5 | http://localhost:8291 |

```bash
make up-symfony8      # prints "Demo started at: http://localhost:8291"
make up-symfony7      # http://localhost:8290
make setup-symfony8   # composer install + database schema
make down-symfony8
make demo-smoke       # boots each demo in turn (one stack at a time) and expects HTTP 200
```

- FrankenPHP **worker mode** by default (`FRANKENPHP_MODE=worker`: kernel kept alive, not reset between requests);
  `classic` in `.env` + recreate.
- Pages use **UiKit**'s demo platform layout and default theme (no CSS framework, no CDN).
- Both ports are bound to 127.0.0.1. MySQL 8.4 runs on the private Compose network (no published port, demo credentials).
- The two demos are identical apart from the Symfony version.

See [symfony8/README.md](symfony8/README.md) for what the demo shows and how to try it.
