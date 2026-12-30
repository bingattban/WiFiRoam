# Wi-Fi Roam | تجوال واي فاي — Production Nginx + Vue 3 SPA Image (Phase 25.1)

FROM node:22.24.0-alpine AS frontend_builder
WORKDIR /build
COPY frontend/package.json frontend/package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY frontend/ ./
RUN npm run build

FROM nginx:1.30.9-alpine AS production
# Refresh security patches from the pinned Alpine branch.
RUN apk upgrade --no-cache
COPY infra/docker/nginx/15-trusted-host-proxy.sh /docker-entrypoint.d/15-trusted-host-proxy.sh
COPY infra/docker/nginx/default.conf /etc/nginx/conf.d/default.conf
COPY --from=frontend_builder /build/dist /var/www/frontend
COPY backend/public /var/www/html/public

HEALTHCHECK --interval=30s --timeout=5s --start-period=10s --retries=3 \
    CMD wget -qO- http://127.0.0.1/api/v1/health/live || exit 1
