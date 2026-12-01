#!/bin/bash

echo ">>>>> Preparing storage directories"
mkdir -p /var/www/storage/framework/{cache,sessions,views} /var/www/storage/logs /var/www/bootstrap/cache
chmod -R 0777 /var/www/storage /var/www/bootstrap/cache
