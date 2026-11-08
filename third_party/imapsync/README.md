# imapsync 2.326

Unmodified Perl source by Gilles LAMIRAL, under the NOLIMIT Public License.
Bundled so a native checkout uses the same version as the pinned Docker worker.

- Upstream: https://imapsync.lamiral.info/
- Source: `/usr/bin/imapsync` from the project's previously reviewed image,
  `gilleslamiral/imapsync@sha256:ece980cb0fd2806369975d2989a3e8d9fbf28d632cdd45a05961a1e511612ed5`.
- SHA-256: `d81180a612f69678d0fed5286ac4459559380df5fa5b5a8976e262a9066cb69d`.

The setup script verifies this checksum and installs its Perl dependencies via
system packages. It does not replace a system-wide imapsync installation.
