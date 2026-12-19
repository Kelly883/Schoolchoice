# Schoolchoice frontend (Next.js 16) production image.
#
# IMPORTANT build-time environment: NEXT_PUBLIC_* values are inlined into
# the browser bundle at build time, and the /api/v1 rewrite destination
# in next.config.ts (API_BASE_URL) is baked into the routes manifest at
# build time. Changing these at container runtime has NO effect; rebuild
# the image with new build args when the API domain changes.
# Exception: API_URL (server-side SSR fetch in src/lib/public-site.ts)
# is read at RUNTIME, so compose/Render set it as a container env var,
# not a build arg. NEXT_PUBLIC_SCHOOL_NAME is both: build arg for the
# browser bundle, runtime env for SSR (keep the two in sync).

FROM node:22-alpine AS deps
RUN apk add --no-cache libc6-compat
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund

FROM node:22-alpine AS builder
RUN apk add --no-cache libc6-compat
WORKDIR /app
COPY --from=deps /app/node_modules ./node_modules
COPY . .

ARG NEXT_PUBLIC_API_URL=http://localhost:8000/api/v1
ARG NEXT_PUBLIC_APP_URL=http://localhost:3000
ARG NEXT_PUBLIC_SCHOOL_NAME=
ARG API_BASE_URL=http://localhost:8000/api/v1
ENV NEXT_PUBLIC_API_URL=$NEXT_PUBLIC_API_URL \
    NEXT_PUBLIC_APP_URL=$NEXT_PUBLIC_APP_URL \
    NEXT_PUBLIC_SCHOOL_NAME=$NEXT_PUBLIC_SCHOOL_NAME \
    API_BASE_URL=$API_BASE_URL \
    NEXT_TELEMETRY_DISABLED=1

RUN npm run build

FROM node:22-alpine AS runner
RUN apk add --no-cache libc6-compat
WORKDIR /app

ENV NODE_ENV=production \
    NEXT_TELEMETRY_DISABLED=1 \
    PORT=3000 \
    HOSTNAME=0.0.0.0

# Standalone output (next.config.ts output: 'standalone') carries its
# own traced node_modules; static assets and public/ are copied beside it.
COPY --from=builder /app/public ./public
COPY --from=builder --chown=node:node /app/.next/standalone ./
COPY --from=builder --chown=node:node /app/.next/static ./.next/static

USER node
EXPOSE 3000

HEALTHCHECK --interval=30s --timeout=5s --start-period=30s --retries=3 \
    CMD wget -q -O /dev/null "http://127.0.0.1:${PORT:-3000}/" || exit 1

CMD ["node", "server.js"]
