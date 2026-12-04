FROM php:8.3-cli
WORKDIR /app
COPY kiem_lai_cung_denius.php index.php
ENV BCR_DATA_DIR=/data
RUN mkdir -p /data
EXPOSE 10000
CMD ["sh", "-c", "php -S 0.0.0.0:${PORT:-10000} index.php"]
