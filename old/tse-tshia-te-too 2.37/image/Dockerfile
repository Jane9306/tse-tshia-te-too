# 跟上課的 php-server 範例一樣：PHP 內建的網頁伺服器
FROM php:8.5-cli

# 連 MariaDB 要用的 PDO 擴充（課堂講義：PHP Data Objects）
RUN docker-php-ext-install pdo_mysql

WORKDIR /app

# 只複製程式；開發時 docker-compose.yml 會把資料夾直接掛進來，改了存檔就生效，不用重建
COPY src/ /app/src/
COPY lib/ /app/lib/
COPY tools/ /app/tools/
COPY custom.ini /usr/local/etc/php/conf.d/

EXPOSE 80

# 網站根目錄是 /app/src；lib（共用程式）、tools（建資料庫）放在外面，瀏覽器看不到
CMD ["php", "-S", "0.0.0.0:80", "-t", "/app/src"]
