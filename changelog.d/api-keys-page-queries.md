### Fixed

- **API keys page.** The page checks the person who issued the keys once, not once per key and permission. With nine keys it runs about 80 database queries, down from about 300.
