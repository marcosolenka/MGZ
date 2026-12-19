FROM node:26-alpine AS base

WORKDIR /app

COPY package.json ./
RUN npm install

FROM base AS dev

COPY . .

EXPOSE 5173

CMD ["npm", "run", "dev", "--", "--host", "0.0.0.0", "--port", "5173"]

FROM base AS builder

COPY . .
RUN npm run build

FROM nginx:1.30-alpine AS prod

COPY nginx.prod.conf /etc/nginx/conf.d/default.conf
COPY --from=builder /app/dist /usr/share/nginx/html

EXPOSE 80
