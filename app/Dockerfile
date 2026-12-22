FROM python:3.13-slim
ENV PYTHONDONTWRITEBYTECODE=1 PYTHONUNBUFFERED=1
WORKDIR /app
COPY requirements.txt .
RUN pip install --no-cache-dir -r requirements.txt
COPY . .
RUN CRM_SECRET_KEY=build-only python manage.py collectstatic --noinput
RUN useradd --create-home crm && mkdir -p /data/media /data/backups && chown -R crm /app /data
USER crm
ENV CRM_MEDIA_ROOT=/data/media CRM_BACKUP_DIR=/data/backups CRM_BEHIND_PROXY=1
EXPOSE 8000
CMD ["sh", "-c", "python manage.py migrate --noinput && gunicorn templecrm.wsgi --bind 0.0.0.0:${PORT:-8000} --workers ${WEB_WORKERS:-3} --threads ${WEB_THREADS:-2} --access-logfile -"]
