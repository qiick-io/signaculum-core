### Fixed

- **Group roles and members.** Creating or editing a group refuses role and member IDs that are not positive integers, such as `true` or `"1.0"`. An ID the super-admin checks cannot read now counts as super-admin, so identity confirmation and the super-admin refusal are never skipped for it.
