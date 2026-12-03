#!/bin/bash
php -d upload_max_filesize=4G -d post_max_size=4G -d memory_limit=1024M -S 0.0.0.0:8080
