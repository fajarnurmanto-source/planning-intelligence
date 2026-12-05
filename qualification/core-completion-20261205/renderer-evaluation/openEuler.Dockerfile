ARG BASE
FROM ${BASE}
# Existing distribution solver, exact fixed backport packages; require RPM
# signatures using the publisher image's installed trust key. No source build.
RUN test -f /etc/pki/rpm-gpg/RPM-GPG-KEY-openEuler && \
    dnf -y --disablerepo='*' \
      --repofrompath=pi-os,https://repo.openeuler.org/openEuler-24.03-LTS-SP4/OS/x86_64/ \
      --repofrompath=pi-update,https://repo.openeuler.org/openEuler-24.03-LTS-SP4/update/x86_64/ \
      --setopt=pi-os.gpgcheck=1 --setopt=pi-update.gpgcheck=1 \
      --setopt=pi-os.gpgkey=file:///etc/pki/rpm-gpg/RPM-GPG-KEY-openEuler \
      --setopt=pi-update.gpgkey=file:///etc/pki/rpm-gpg/RPM-GPG-KEY-openEuler \
      --setopt=install_weak_deps=False --setopt=timeout=30 --setopt=retries=1 \
      install poppler-23.12.0-17.oe2403sp4.x86_64 poppler-utils-23.12.0-17.oe2403sp4.x86_64 && \
    test "$(rpm -q poppler)" = 'poppler-23.12.0-17.oe2403sp4.x86_64' && \
    test "$(rpm -q poppler-utils)" = 'poppler-utils-23.12.0-17.oe2403sp4.x86_64' && \
    dnf clean all
USER 65534:65534
