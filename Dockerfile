FROM php:8.2-apache

# Install system libraries, PostgreSQL PHP drivers, Composer tools, and Python 3
RUN apt-get update && apt-get install -y \
    libpq-dev \
    libzip-dev \
    libxml2-dev \
    libcurl4-openssl-dev \
    git \
    unzip \
    python3 \
    python3-pip \
    && docker-php-ext-install pdo_pgsql pgsql zip xml curl \
    && ln -sf /usr/bin/python3 /usr/bin/python \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

# Install Composer
COPY --from=composer:latest /usr/bin/composer /usr/bin/composer

# Copy project files into Apache's web root
WORKDIR /var/www/html
COPY . /var/www/html/

# Install PHP dependencies if composer.json exists
RUN if [ -f "composer.json" ]; then composer install --no-dev --optimize-autoloader; fi

# Install Python libraries
RUN if [ -f "requirements.txt" ]; then pip3 install --break-system-packages -r requirements.txt; fi \
    && pip3 install --break-system-packages PyPDF2 pandas psycopg2-binary python-dotenv

# Ensure uploads folder exists and Apache (www-data) has write permission
RUN mkdir -p /var/www/html/uploads/assignments /var/www/html/uploads/exams /var/www/html/storage/logs \
    && chown -R www-data:www-data /var/www/html \
    && chmod -R 755 /var/www/html \
    && chmod -R 775 /var/www/html/uploads /var/www/html/storage

# Block browser access to logs, uploads, Python scripts and other internal files
COPY docker/apache-security.conf /etc/apache2/conf-available/plangenius-security.conf
RUN a2enconf plangenius-security

# Production error handling: never show PHP errors to visitors, send them to Render's Logs tab
RUN printf 'display_errors = Off\ndisplay_startup_errors = Off\nlog_errors = On\nerror_log = /dev/stderr\nerror_reporting = E_ALL & ~E_DEPRECATED\n' \
    > "$PHP_INI_DIR/conf.d/zz-plangenius-errors.ini"

# Keep logins in the Supabase database (Render's disk is wiped on every restart/deploy).
# Logins last 1 day of inactivity; cookies are HTTPS-only, hidden from JavaScript, and same-site.
RUN printf 'auto_prepend_file = /var/www/html/includes/session_bootstrap.php\nsession.gc_maxlifetime = 86400\nsession.use_strict_mode = 1\nsession.cookie_httponly = 1\nsession.cookie_secure = 1\nsession.cookie_samesite = Lax\n' \
    > "$PHP_INI_DIR/conf.d/zz-plangenius-sessions.ini"

# Configure Apache to listen on Render's dynamic PORT (defaults to 10000)
CMD sed -i "s/80/${PORT:-10000}/g" /etc/apache2/sites-available/000-default.conf /etc/apache2/ports.conf \
    && apache2-foreground