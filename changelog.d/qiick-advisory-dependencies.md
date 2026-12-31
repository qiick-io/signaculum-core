### Security

- Update Laravel Outbound to 1.0.0-rc.9 and Laravel Audit to 1.0.0-rc.17 for [GHSA-hvh5-cgq8-52m5](https://github.com/qiick-io/laravel-outbound/security/advisories/GHSA-hvh5-cgq8-52m5) and [GHSA-7q4m-rcvv-3p2v](https://github.com/qiick-io/laravel-audit/security/advisories/GHSA-7q4m-rcvv-3p2v).
- Update the locked CBOR decoder for [GHSA-g5f9-xc77-6mhq](https://github.com/Spomky-Labs/cbor-php/security/advisories/GHSA-g5f9-xc77-6mhq).

### Upgrade notes

- The upgrade reports audit chain evidence initialisations that need an operator review. Compare each initialisation with the pre-upgrade backup and record the review before treating the `audit:verify` result as complete.
