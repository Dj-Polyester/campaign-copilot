FROM node:22-alpine AS assets
WORKDIR /studio
COPY package*.json ./
RUN npm ci
COPY *.ts *.json index.html style.css ./
RUN npm run build

# Serve the compiled studio from the same PHP image as the API.
FROM backend_image
COPY --from=assets /studio/dist /web
