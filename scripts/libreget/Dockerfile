FROM node:26.13.0-bookworm AS tools
WORKDIR /tools
RUN curl -fsSL --retry 3 --connect-timeout 10 --max-time 120 https://github.com/OpenSelena/libreget/releases/download/v1.0.1/libreget-cli-1.0.1-x86_64-unknown-linux-gnu.tar.gz -o cli.tar.gz \
 && echo 'bbbd55810c555c5a85fb46ec32f29381d3a90c81752ae180f9b13fc91e8e6020  cli.tar.gz' | sha256sum -c - \
 && tar xzf cli.tar.gz libreget-cli \
 && curl -fsSL --retry 3 --connect-timeout 10 --max-time 120 https://github.com/yt-dlp/yt-dlp/releases/download/2026.12.12/yt-dlp_linux -o yt-dlp \
 && echo '57fb976d662123be366065e364f0f4a8924007c2988c7b1ca3b309201333cc7a  yt-dlp' | sha256sum -c - \
 && chmod 755 libreget-cli yt-dlp

FROM scratch AS bundle
COPY --from=tools /usr/local/bin/node /node
COPY --from=tools /tools/yt-dlp /yt-dlp
COPY --from=tools /tools/libreget-cli /libreget-cli

FROM node:26.13.0-bookworm-slim AS nas
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --omit=dev --ignore-scripts --no-audit --no-fund \
 && apt-get update && apt-get install -y --no-install-recommends ca-certificates util-linux \
 && rm -rf /var/lib/apt/lists/*
COPY --from=tools /tools/yt-dlp /usr/local/bin/yt-dlp
COPY protocol.cjs threads.cjs nas.cjs ./
# Container Manager can use the classic builder, without BuildKit COPY flags.
RUN chmod 0444 package.json package-lock.json protocol.cjs threads.cjs nas.cjs
USER 65534:65534
CMD ["node", "nas.cjs"]

FROM debian:trixie-slim
RUN apt-get update && apt-get install -y --no-install-recommends \
    ca-certificates ffmpeg util-linux php-cli php-curl php-mbstring php-gd php-intl php-xml php-sqlite3 php-mysql git \
 && rm -rf /var/lib/apt/lists/*
COPY --from=bundle / /usr/local/bin/
# Select LibreGet's bundled-dependencies mode. Do not fetch updates per job.
ENV FLATPAK_ID=org.libreget.cli HOME=/tmp
USER 65534:65534
WORKDIR /tmp
RUN libreget-cli --version && yt-dlp --version && node --version && ffprobe -version && php -v
CMD ["libreget-cli", "--help"]
