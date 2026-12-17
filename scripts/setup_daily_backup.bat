@echo off
chcp 65001 >nul
echo ====================================================================
echo  PRISM Music - Cai dat lich tu dong sao luu CSDL 02:00 hang ngay
echo ====================================================================
echo.

schtasks /create /tn "PRISM_Music_Daily_Backup" /tr "\"C:\xampp\php\php.exe\" \"C:\xampp\htdocs\prism\scripts\auto_backup.php\"" /sc daily /st 02:00 /f

if %ERRORLEVEL% EQU 0 (
    echo.
    echo [THANH CONG] Da tao tac vu Windows Task Scheduler: PRISM_Music_Daily_Backup
    echo  - Thoi gian chay: 02:00 sang moi ngay
    echo  - Lenh thuc thi : "C:\xampp\php\php.exe" "C:\xampp\htdocs\prism\scripts\auto_backup.php"
) else (
    echo.
    echo [LOI] Khong the tao tac vu. Hay chay file nay voi quyen Administrator ^(Run as administrator^).
)
echo.
pause
