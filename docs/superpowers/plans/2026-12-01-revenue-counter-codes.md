# Revenue counter codes

Approved direction: visitors enter a counter-specific code, without accounts. Existing master codes and links retain full access. The server derives the source and counter from the bearer token and enforces it before querying revenue. Counter codes can be generated, replaced and revoked by the existing administrator UI.

1. Add isolated code configurations per source/counter; hash secrets, reuse throttling, bind tokens to configuration versions. Test scope isolation, rotation, revocation and master compatibility.
2. Add administrator scope listing/generation/revocation and report filtering. Reject cross-counter and cross-source requests; return only the authorized counter metadata. Exercise real HTTP endpoints.
3. Pass verified scope through the existing gate; lock report filters to that scope and allow changing codes. Add scope selection and revocation to code management. Verify browser behavior, existing tests and build.

Implementation decisions: keep the existing PHP/SQLite/MySQL and React stack; additive tables avoid changing existing configuration rows. Work in the current checkout and preserve unrelated local edits. No deployment or production credential creation is included.
