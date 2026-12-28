FROM mysql:8.4

RUN microdnf remove -y mysql-shell \
    && microdnf update -y shadow-utils sqlite-libs \
    && microdnf clean all