### Fixed

- **Record IDs in group and member forms.** A group's member and role IDs, and the user ID for a new organisation member, must be a positive whole number sent as a number or as plain digits (`5` or `"5"`). The forms refuse other forms, such as `true`, `5.0`, `"05"`, `" 5"` or `"5.0"`, instead of reading them as another record. Identity confirmation for a group write is asked when the submitted roles include the super-admin role. The access check, confirmation and the write read the IDs the same way.
