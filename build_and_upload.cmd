@echo off
call npm run build
if exist public\.htaccess copy /Y public\.htaccess out\.htaccess
call python upload.py
