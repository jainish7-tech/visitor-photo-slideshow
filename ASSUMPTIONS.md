

### 1.2 What if a visitor enters a name + last-4 that matches an existing visitor but is a different person?

**Assumption:** The system treats them as the same visitor and shows prior photos. This is a known trade-off of lightweight identification.

- **Accepted risk:** Name + last-4 has only 10,000 possible values, so a determined person could guess another visitor's identifier. Mitigations: the identifier is optional (anonymous visitors are possible), the visitor-lookup endpoint is rate-limited, and the consent screen discloses that photos may be shown alongside prior photos associated with the same name and identifier. This is documented as a **kiosk-grade risk** — acceptable for a casual venue, not for high-security contexts.
