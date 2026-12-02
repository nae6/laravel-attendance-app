FROM nginx:1.30.6

# 公式イメージに Debian の修正版が反映されるまでの暫定措置
# zlib の脆弱性（CVE-2026-85091, CVE-2026-76844）対応 #142
# krb5・glibc の脆弱性対応 #156
RUN apt-get update \
    && apt-get install -y --no-install-recommends --only-upgrade \
        zlib1g \
        libkrb5-3 \
        libgssapi-krb5-2 \
        libk5crypto3 \
        libkrb5support0 \
        libc6 \
    && rm -rf /var/lib/apt/lists/*
