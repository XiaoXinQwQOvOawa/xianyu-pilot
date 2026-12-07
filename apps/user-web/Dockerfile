FROM node:24.18.0-alpine AS build
WORKDIR /app
COPY package*.json ./
RUN test "$(node --version)" = "v24.18.0" \
    && test "$(npm --version)" = "11.16.0" \
    && npm ci --no-audit --no-fund --strict-allow-scripts
COPY . .

# 协议与隐私政策链接（构建期注入，Vite 只识别 VITE_ 前缀变量）
# 默认使用随包发布的 /terms.html 与 /privacy.html，可通过构建参数覆盖为外部地址。
ARG VITE_TERMS_URL=/terms.html
ARG VITE_PRIVACY_URL=/privacy.html
ARG VITE_ICP_LICENSE=
ENV VITE_TERMS_URL=$VITE_TERMS_URL \
    VITE_PRIVACY_URL=$VITE_PRIVACY_URL \
    VITE_ICP_LICENSE=$VITE_ICP_LICENSE

RUN npm run build

FROM nginxinc/nginx-unprivileged:1.30.3-alpine
COPY --from=build --chown=101:101 /app/dist /usr/share/nginx/html
COPY nginx.conf /etc/nginx/conf.d/default.conf
EXPOSE 8080
