### Security

- **Markdown rendering.** `league/commonmark` 2.12.0 fixes GHSA-5gh6-chcf-gvwv, a denial of service in its Embed extension. Signaculum renders Markdown only in emails, through Laravel's mail Markdown with the CommonMark core and Table extensions, and never enables the Embed extension.
