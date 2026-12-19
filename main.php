<?php
/**
 * RAR archives on Windows (WinRAR), Ubuntu/Debian (RARLAB's rar from apt) and Fedora.
 * Creating .rar archives needs RAR itself (canCreate()). Extracting and testing (canRead()) also work with only an unrar, or with 7zip
 * through the e_7zip package if its 7zip can open .rar files. mode() says which: "full", "readonly" or "none".
 *
 * Fedora doesn't package rar, so there it is a choice, asked once at startup: read only (Fedora's own unrar, which is unrar-free) or
 * full (rar from the negativo17 repository, a third party repository that is added for it).
 */
class e_rar{
    // Used when the latest version can't be read from rarlab.com.
    private static $fallbackUrl = 'https://www.rarlab.com/rar/winrar-x64-723.exe';
    // negativo17's repository for Fedora, which has RARLAB's rar.
    private const NEGATIVO17_REPO = 'https://negativo17.org/repos/fedora-rar.repo';

    public static function init():void{
        // Questions need someone at a terminal. Unattended runs skip them,
        // and create(), extract() and test() just return false if RAR is missing.
        if(!sysenv::terminalInfo()['tty']){
            return;
        }

        if(PHP_OS_FAMILY !== 'Windows' && linuxcmd::packageManager() === 'dnf'){
            self::initFedora();
            return;
        }

        if(!self::path()){
            if(PHP_OS_FAMILY === 'Windows'){
                echo "A package requires WinRAR to create .rar archives, do you want to install it? You will be asked for administrator access.\n";
            }
            else{
                echo "A package requires rar to create .rar archives, do you want to install it?\n";
            }
            if(user_input::yesNo()){
                self::install();
            }
        }
    }

    /**
     * Finds the rar command line executable.
     *
     * @return string|null The full path, or null if RAR is not installed.
     */
    public static function path():?string{
        if(PHP_OS_FAMILY === 'Windows'){
            foreach(['C:\\Program Files\\WinRAR\\Rar.exe','C:\\Program Files (x86)\\WinRAR\\Rar.exe'] as $path){
                if(is_file($path)){
                    return $path;
                }
            }
            return cmd::which('rar');
        }

        if($found = cmd::which('rar')){
            return $found;
        }
        foreach(['/usr/bin/rar','/usr/local/bin/rar'] as $path){
            if(is_file($path) && is_executable($path)){
                return $path;
            }
        }
        return null;
    }

    /**
     * Checks whether a bare rar command works.
     *
     * @return boolean Whether rar is on PATH.
     */
    public static function isRegistered():bool{
        return cmd::which('rar') !== null;
    }

    /**
     * Fedora: asks whether rar should be read only or full, once (the answer is kept in this package's settings as linuxMode).
     * Asked again only if what was chosen isn't installed any more.
     */
    private static function initFedora():void{
        if(self::canCreate()){
            return;
        }
        $chosen = settings::read('linuxMode');
        if($chosen === 'readonly' && self::canRead()){
            return;
        }
        if($chosen === 'none'){
            return;
        }

        echo "A package uses .rar archives. Fedora doesn't have rar itself, how should it be set up?\n"
            . "  1: Read only - Fedora's own unrar, which can open .rar archives but not create them\n"
            . "     (enough for mcservers, which makes 7z backups and only needs to open older .rar ones)\n"
            . "  2: Full - rar from the negativo17 repository, a third party repository that is added for it, which can also create .rar archives\n"
            . "  3: Neither, and don't ask again (it can be set up later with e_rar::install())\n";
        $answer = trim((string) user_input::await(true));
        if($answer === "1" || $answer === "2"){
            if(self::install($answer === "2")){
                settings::set('linuxMode', $answer === "2" ? 'full' : 'readonly', true);
            }
        }
        elseif($answer === "3"){
            settings::set('linuxMode', 'none', true);
            echo "OK, .rar archives can't be opened or created until rar is set up\n";
        }
        else{
            echo "Not set up, you will be asked again next time\n";
        }
    }

    /**
     * Finds an unrar executable (RARLAB's unrar, or a compatible one such as Fedora's unrar-free), which can only open .rar archives.
     *
     * @return string|null The full path, or null if there is none.
     */
    public static function unrarPath():?string{
        if(PHP_OS_FAMILY === 'Windows'){
            foreach(['C:\\Program Files\\WinRAR\\UnRAR.exe','C:\\Program Files (x86)\\WinRAR\\UnRAR.exe'] as $path){
                if(is_file($path)){
                    return $path;
                }
            }
            return cmd::which('unrar');
        }
        if($found = cmd::which('unrar')){
            return $found;
        }
        foreach(['/usr/bin/unrar','/usr/local/bin/unrar'] as $path){
            if(is_file($path) && is_executable($path)){
                return $path;
            }
        }
        return null;
    }
    /**
     * Whether .rar archives can be created: RAR itself is installed.
     */
    public static function canCreate():bool{
        return self::path() !== null;
    }
    /**
     * Whether .rar archives can be extracted and tested: RAR, an unrar, or 7zip with RAR support (through e_7zip).
     */
    public static function canRead():bool{
        return self::path() !== null || self::unrarPath() !== null || (class_exists('e_7zip') && e_7zip::supportsRar());
    }
    /**
     * What can be done with .rar archives on this PC.
     *
     * @return string "full" (create, extract and test), "readonly" (extract and test only) or "none".
     */
    public static function mode():string{
        return self::canCreate() ? 'full' : (self::canRead() ? 'readonly' : 'none');
    }

    /**
     * Installs RAR. On Windows WinRAR, on Ubuntu/Debian RARLAB's rar from apt. On Fedora a full rar from the negativo17 repository,
     * or with $full false only Fedora's own unrar (read only).
     *
     * @param boolean $full Whether .rar archives need creating, not just opening. Only makes a difference on Linux.
     * @return boolean Whether it is installed now (with $full false: whether .rar archives can be read).
     */
    public static function install(bool $full=true):bool{
        if(self::path()){
            mklog(1, "RAR already installed");
            return self::register();
        }
        if(!$full && self::canRead()){
            mklog(1, "RAR archives can already be read (" . (self::unrarPath() ?? "7zip") . ")");
            return true;
        }

        if(!(PHP_OS_FAMILY === 'Windows' ? self::installWindows() : self::installLinux($full))){
            return false;
        }

        if(!$full && !self::path()){
            mklog(1, "Installed unrar, .rar archives can be opened but not created");
            return true;
        }
        mklog(1, "Installed RAR");
        return self::register();
    }

    /**
     * Makes the rar command work, does nothing if it already does. Not needed by this package's own methods, which use the full path.
     *
     * @return boolean Whether rar is on PATH now.
     */
    public static function register():bool{
        if(self::isRegistered()){
            return true;
        }

        $exe = self::path();
        if(!$exe){
            mklog(3, "Cannot register rar on PATH: RAR is not installed");
            return false;
        }

        if(!cmd::addToPath($exe, 'rar')){
            return false;
        }

        mklog(1, "Registered rar on PATH");
        return true;
    }

    /**
     * Creates a .rar archive from a file or folder, a folder is stored with its own name at the top of the archive.
     * If the archive already exists the input is added to it. Never asks questions, returns false if RAR is not installed.
     *
     * @param string $inPath The file or folder to archive.
     * @param string $outRar The archive to create.
     * @return boolean Whether the archive was created.
     */
    public static function create(string $inPath, string $outRar):bool{
        if(!self::canCreate()){
            mklog(2, "Cannot create $outRar: RAR is not installed" . (self::canRead() ? ", only an unrar that can open .rar archives" : ""));
            return false;
        }
        if(!file_exists($inPath)){
            mklog(2, "Cannot archive $inPath: not found");
            return false;
        }

        $command = self::createCmd($inPath, $outRar);
        if(!$command){
            return false;
        }

        mklog(1, 'Creating rar of ' . $inPath);
        return self::run($command, "create $outRar");
    }

    /**
     * Gets the command create() would run.
     *
     * @param string $inPath The file or folder to archive.
     * @param string $outRar The archive to create.
     * @return string|null The command, or null if RAR is not installed.
     */
    public static function createCmd(string $inPath, string $outRar):?string{
        $exe = self::path();
        if(!$exe){
            mklog(2, 'Cannot create a rar archive: RAR is not installed');
            return null;
        }

        // a: add, -ep1: names start from the input itself (not its parent folders), -r: recurse into folders.
        return cmd::arg($exe) . ' a -ep1 -r ' . cmd::arg($outRar) . ' ' . cmd::arg($inPath);
    }

    /**
     * Extracts a .rar archive, keeping its folders. Existing files in the destination are overwritten.
     * Uses RAR when installed, otherwise 7zip through the e_7zip package. Never asks questions, returns false if neither is installed.
     *
     * @param string $archive The archive to extract.
     * @param string $destDir The folder to extract into, created if it doesn't exist.
     * @return boolean Whether the archive was extracted.
     */
    public static function extract(string $archive, string $destDir):bool{
        if(!is_file($archive)){
            mklog(2, "Cannot extract $archive: file not found");
            return false;
        }

        if(!files::ensureFolder($destDir)){
            mklog(2, "Cannot extract $archive: failed to create $destDir");
            return false;
        }
        $command = self::extractCmd($archive, $destDir);
        if($command === null){
            mklog(2, "Cannot extract $archive: neither RAR, unrar nor 7zip with RAR support is installed");
            return false;
        }
        return self::run($command, "extract $archive");
    }
    /**
     * Gets the command that extracts a .rar archive, to run it some other way (e.g. in the background with proc_open): with RAR,
     * otherwise an unrar, otherwise 7zip if it can open .rar files. Exit codes: 0 ok, 1 warning, 2 or more an error.
     * The destination folder needs to exist.
     *
     * @param string $archive The archive to extract.
     * @param string $destDir The folder to extract into.
     * @return string|null The command, or null if nothing that can open .rar archives is installed.
     */
    public static function extractCmd(string $archive, string $destDir):?string{
        // x: extract with folders, -o+: overwrite existing files, -y: yes to all (RARLAB's rar and unrar, and unrar-free's compatible syntax).
        // They need the trailing separator to treat it as a folder.
        $dest = rtrim($destDir, '\\/') . DIRECTORY_SEPARATOR;
        if($rar = self::path()){
            return cmd::arg($rar) . ' x -o+ -y ' . cmd::arg($archive) . ' ' . cmd::arg($dest);
        }
        if($unrar = self::unrarPath()){
            $command = cmd::arg($unrar) . ' x -o+ -y ' . cmd::arg($archive) . ' ' . cmd::arg($dest);
            if(PHP_OS_FAMILY === 'Windows'){
                return $command;
            }
            // unrar-free (Fedora's unrar) exits with 0 even when it fails, it only says so: "All OK" or "1 Failed". So it is run in a
            // shell that exits with 2 (or its own code if higher) unless "All OK" was said, as RARLAB's unrar does too, so the exit code
            // can be trusted either way. Not 1: callers take 1 as a warning, which still extracted everything.
            $check = 'out=$("$@" 2>&1); c=$?; printf "%s\\n" "$out"; case "$out" in *"All OK"*) exit $c;; esac; [ $c -gt 2 ] && exit $c; exit 2';
            return 'sh -c ' . cmd::arg($check) . ' sh ' . $command;
        }
        if(class_exists('e_7zip') && e_7zip::supportsRar() && method_exists('e_7zip', 'extractCmd')){
            return e_7zip::extractCmd($archive, $destDir);
        }
        return null;
    }

    /**
     * Checks a .rar archive's integrity. Uses RAR when installed, otherwise 7zip through the e_7zip package.
     * Never asks questions, returns false if neither is installed.
     *
     * @param string $archive The archive to test.
     * @return boolean Whether the archive is intact.
     */
    public static function test(string $archive):bool{
        if(!is_file($archive)){
            mklog(2, "Cannot test $archive: file not found");
            return false;
        }

        $exe = self::path();
        if($exe){
            return self::run(cmd::arg($exe) . ' t -y ' . cmd::arg($archive), "test $archive");
        }

        if($unrar = self::unrarPath()){
            // RARLAB's unrar has t (test) and says "All OK". unrar-free (Fedora's unrar) has no test and its exit codes can't be trusted,
            // so there the archive is extracted to a temporary folder instead (see extractCmd()), which checks the same thing.
            exec(cmd::arg($unrar) . ' t -y ' . cmd::arg($archive) . ' 2>&1', $out, $code);
            if($code === 0 && str_contains(implode("\n", $out), "All OK")){
                return true;
            }
            $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'e_rar_test_' . getmypid() . '_' . mt_rand();
            $command = files::ensureFolder($tmp) ? self::extractCmd($archive, $tmp) : null;
            $ok = $command !== null && self::run($command, "test $archive");
            exec((PHP_OS_FAMILY === 'Windows' ? 'rmdir /s /q ' : 'rm -rf ') . cmd::arg($tmp) . (PHP_OS_FAMILY === 'Windows' ? ' >NUL 2>&1' : ' >/dev/null 2>&1'));
            return $ok;
        }

        if(class_exists('e_7zip') && e_7zip::supportsRar()){
            return e_7zip::test($archive);
        }

        mklog(2, "Cannot test $archive: neither RAR, unrar nor 7zip with RAR support is installed");
        return false;
    }

    private static function run(string $command, string $action):bool{
        exec($command . ' 2>&1', $out, $code);

        // 0 = ok, 1 = non fatal warning, 2+ = real error.
        if($code > 1){
            mklog(3, "RAR failed to $action (exit $code):\n" . implode("\n", array_slice($out, -10)));
            return false;
        }
        if($code === 1){
            mklog(2, "RAR finished $action with warnings:\n" . implode("\n", array_slice($out, -10)));
        }
        return true;
    }

    //Windows
    private static function installWindows():bool{
        $url = self::latestWindowsUrl();

        $tmp = 'temp\\e_rar';
        if(!files::ensureFolder($tmp)){
            mklog(3, "Failed to ensure temporary download directory");
            return false;
        }
        $installer = $tmp . '\\' . basename($url);
        @unlink($installer); // left over from an earlier failed run, downloadFile won't overwrite it

        if(!downloader::downloadFile($url, $installer)){
            @unlink($installer);
            return false;
        }

        // Elevated processes start in System32, so the installer needs its full path.
        mklog(1, "Installing WinRAR, accept the administrator prompt to continue");
        $code = windowscmd::runElevated(realpath($installer), ['/s']);
        @unlink($installer);

        if($code === 1223){
            mklog(2, "WinRAR install was cancelled at the administrator prompt");
            return false;
        }
        if(!self::path()){
            mklog(3, "Failed to install WinRAR (installer exit $code)");
            return false;
        }
        return true;
    }

    /**
     * Reads the newest English 64-bit WinRAR release from rarlab.com, falling back to a known version.
     */
    private static function latestWindowsUrl():string{
        $curl = curl_init('https://www.rarlab.com/download.htm');
        curl_setopt_array($curl, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT => 15,
        ]);
        $html = curl_exec($curl);

        // Matches winrar-x64-723.exe but not betas (winrar-x64-730b2.exe) or other languages (winrar-x64-723de.exe).
        if(is_string($html) && preg_match_all('#/rar/winrar-x64-(\d+)\.exe#', $html, $m)){
            return 'https://www.rarlab.com/rar/winrar-x64-' . max(array_map('intval', $m[1])) . '.exe';
        }

        mklog(2, "Could not read the latest WinRAR version from rarlab.com, using " . basename(self::$fallbackUrl));
        return self::$fallbackUrl;
    }

    //Linux
    private static function installLinux(bool $full):bool{
        $manager = linuxcmd::packageManager();
        if($manager === null){
            mklog(3, "Automatic RAR install needs apt (Ubuntu/Debian) or dnf (Fedora), please install " . ($full ? "rar" : "unrar") . " with your package manager");
            return false;
        }
        if(!is_admin::check()){
            mklog(1, "Installing " . ($full ? "rar" : "unrar") . " needs root, you may be asked for your sudo password");
        }

        if($manager === 'apt'){
            // rar and unrar are RARLAB's own Linux builds, from Ubuntu's multiverse (Debian: non-free).
            $package = $full ? 'rar' : 'unrar';
            if(!linuxcmd::install(['apt' => $package]) || !($full ? self::path() : self::unrarPath())){
                mklog(3, "Failed to install $package with apt, check the multiverse (Ubuntu) or non-free (Debian) component is enabled");
                return false;
            }
            return true;
        }

        if(!$full){
            // Fedora's unrar is a wrapper for unrar-free (with RPM Fusion's nonfree repository on, it is RARLAB's unrar instead).
            if(!linuxcmd::install(['dnf' => 'unrar']) || !self::unrarPath()){
                mklog(3, "Failed to install unrar with dnf");
                return false;
            }
            return true;
        }

        if(!self::addNegativo17Repository()){
            return false;
        }
        if(linuxcmd::install(['dnf' => 'rar']) && self::path()){
            return true;
        }
        // negativo17's rar can clash with Fedora's unrar, --allowerasing lets dnf replace it.
        if(self::unrarPath() !== null && linuxcmd::sudo('dnf install -y -q --allowerasing rar') === 0 && self::path()){
            return true;
        }
        mklog(3, "Failed to install rar from the negativo17 repository");
        return false;
    }

    /**
     * Fedora: adds negativo17's rar repository, if it isn't there already.
     */
    private static function addNegativo17Repository():bool{
        foreach(glob('/etc/yum.repos.d/*.repo') ?: [] as $file){
            if(str_contains((string) @file_get_contents($file), 'negativo17.org/repos/fedora-rar') || basename($file) === 'fedora-rar.repo'){
                return true;
            }
        }
        mklog(1, "Adding the negativo17 rar repository (" . self::NEGATIVO17_REPO . ")");
        // dnf5 (Fedora 41+) and dnf4 spell this differently.
        if(linuxcmd::sudo('dnf config-manager addrepo --from-repofile=' . cmd::arg(self::NEGATIVO17_REPO)) === 0
            || linuxcmd::sudo('dnf config-manager --add-repo ' . cmd::arg(self::NEGATIVO17_REPO)) === 0){
            return true;
        }
        mklog(3, "Failed to add the negativo17 rar repository");
        return false;
    }
}
