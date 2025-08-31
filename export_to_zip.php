<?php
require_once 'db.php';

// Enable error reporting
error_reporting(E_ALL);
ini_set('display_errors', 1);

function sanitizeFileName($filename) {
    if ($filename === null) {
        $filename = 'untitled';
    }
    // Remove or replace characters that are invalid in filenames
    $filename = preg_replace('/[<>:"\\/\\|?*]/', '_', $filename);
    $filename = preg_replace('/[\x00-\x1f\x7f]/', '', $filename);
    return trim($filename);
}

function createFolderStructure($basePath, $folders, $folderMap = []) {
    // Create a map of folder IDs to folder data
    $folderLookup = [];
    foreach ($folders as $folder) {
        $folderLookup[$folder['folderid']] = $folder;
    }
    
    // Process folders in hierarchical order
    $processed = [];
    $attempts = 0;
    $maxAttempts = count($folders) * 2; // Prevent infinite loops
    
    while (count($processed) < count($folders) && $attempts < $maxAttempts) {
        $attempts++;
        
        foreach ($folders as $folder) {
            // Skip if already processed
            if (isset($processed[$folder['folderid']])) continue;
            
            // Skip root folder (folderid = 1)
            if ($folder['folderid'] == 1) {
                $processed[$folder['folderid']] = $basePath;
                continue;
            }
            
            // Check if parent is processed (or is null/root)
            $parentId = $folder['parent_folderid'];
            if ($parentId === null || $parentId == 1 || isset($processed[$parentId])) {
                // Determine parent path
                $parentPath = $basePath;
                if ($parentId && $parentId != 1 && isset($processed[$parentId])) {
                    $parentPath = $processed[$parentId];
                }
                
                // Create folder path
                $folderName = sanitizeFileName($folder['name']);
                $folderPath = $parentPath . '/' . $folderName;
                
                // Create the directory
                if (!file_exists($folderPath)) {
                    mkdir($folderPath, 0755, true);
                }
                
                $processed[$folder['folderid']] = $folderPath;
            }
        }
    }
    
    return $processed;
}

function exportNotesToZip($userid) {
    if (!$userid) {
        die("Error: No userid parameter provided\n");
    }
    
    $db = Database::getInstance();
    
    // Verify user exists
    $stmt = $db->prepare("SELECT username FROM users WHERE userid = :userid");
    $stmt->bindValue(':userid', $userid, SQLITE3_INTEGER);
    $result = $stmt->execute();
    $user = $result->fetchArray(SQLITE3_ASSOC);
    
    if (!$user) {
        die("Error: User with ID $userid not found\n");
    }
    
    $username = $user['username'];
    
    // Get all user data
    $folders = $db->getFoldersByUser($userid);
    $notes = $db->getNotesByUser($userid);
    $allTags = $db->getTagsByUser($userid);
    
    // Create tags lookup by note ID
    $tagsByNote = [];
    foreach ($allTags as $tag) {
        if (!isset($tagsByNote[$tag['noteid']])) {
            $tagsByNote[$tag['noteid']] = [];
        }
        $tagsByNote[$tag['noteid']][] = $tag['tag'];
    }
    
    // Create temporary directory for export
    $tempDir = sys_get_temp_dir() . '/markit_export_' . $userid . '_' . time();
    if (!mkdir($tempDir, 0755, true)) {
        die("Error: Could not create temporary directory\n");
    }
    
    try {
        // Create folder structure
        $folderPaths = createFolderStructure($tempDir, $folders);
        
        // Create notes as markdown files
        foreach ($notes as $note) {
            // Determine folder path
            $folderid = $note['folderid'];
            $notePath = isset($folderPaths[$folderid]) ? $folderPaths[$folderid] : $tempDir;
            
            // Sanitize filename
            $filename = sanitizeFileName($note['title']) . '.md';
            $filepath = $notePath . '/' . $filename;
            
            // Prepare content with YAML frontmatter
            $content = '';
            
            // Add YAML frontmatter if there are tags
            if (isset($tagsByNote[$note['noteid']]) && !empty($tagsByNote[$note['noteid']])) {
                $content .= "---\n";
                $content .= "tags: " . implode(', ', $tagsByNote[$note['noteid']]) . "\n";
                $content .= "created: " . $note['created_at'] . "\n";
                $content .= "modified: " . $note['updated_at'] . "\n";
                $content .= "---\n\n";
            }
            
            // Add the actual content
            $content .= $note['content'];
            
            // Write the file
            if (file_put_contents($filepath, $content) === false) {
                throw new Exception("Failed to create file: $filepath");
            }
            
            // Set file timestamps to match note timestamps
            if ($note['created_at']) {
                $createdTime = strtotime($note['created_at']);
                $modifiedTime = strtotime($note['updated_at'] ?: $note['created_at']);
                
                if ($createdTime && $modifiedTime) {
                    touch($filepath, $modifiedTime, $createdTime);
                }
            }
        }
        
        // Create tar.gz file using system tar command
        $archiveFilename = sanitizeFileName($username) . '_notes_export_' . date('Y-m-d_H-i-s') . '.tar.gz';
        $archivePath = sys_get_temp_dir() . '/' . $archiveFilename;
        
        // Use system tar command to create archive
        $currentDir = getcwd();
        chdir($tempDir);
        
        $command = sprintf('tar -czf %s .', escapeshellarg($archivePath));
        $output = [];
        $returnCode = 0;
        exec($command, $output, $returnCode);
        
        chdir($currentDir);
        
        if ($returnCode !== 0 || !file_exists($archivePath)) {
            throw new Exception("Failed to create tar.gz file. Return code: $returnCode");
        }
        
        // Clean up temporary directory
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        
        foreach ($iterator as $file) {
            if ($file->isDir()) {
                rmdir($file->getRealPath());
            } else {
                unlink($file->getRealPath());
            }
        }
        rmdir($tempDir);
        
        // Handle output based on how script is called
        if (php_sapi_name() === 'cli') {
            // Command line: move file to current directory
            $finalPath = getcwd() . '/' . $archiveFilename;
            if (rename($archivePath, $finalPath)) {
                echo "Export completed successfully!\n";
                echo "Archive created: $finalPath\n";
                echo "Archive size: " . filesize($finalPath) . " bytes\n";
            } else {
                throw new Exception("Failed to move archive to final location");
            }
        } else {
            // Web browser: send as download
            if (!file_exists($archivePath)) {
                throw new Exception("Archive file was not created successfully");
            }
            
            $archiveSize = filesize($archivePath);
            
            header('Content-Description: File Transfer');
            header('Content-Type: application/gzip');
            header('Content-Disposition: attachment; filename="' . $archiveFilename . '"');
            header('Content-Length: ' . $archiveSize);
            header('Expires: 0');
            header('Cache-Control: must-revalidate');
            header('Pragma: public');
            
            // Output file
            readfile($archivePath);
            
            // Clean up archive file
            unlink($archivePath);
        }
        
    } catch (Exception $e) {
        // Clean up on error
        if (is_dir($tempDir)) {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($tempDir, RecursiveDirectoryIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            
            foreach ($iterator as $file) {
                if ($file->isDir()) {
                    rmdir($file->getRealPath());
                } else {
                    unlink($file->getRealPath());
                }
            }
            rmdir($tempDir);
        }
        
        if (isset($archivePath) && file_exists($archivePath)) {
            unlink($archivePath);
        }
        
        die("Error: " . $e->getMessage() . "\n");
    }
}

// Get userid from command line argument or GET/POST parameter
$userid = null;

// Command line usage
if (php_sapi_name() === 'cli') {
    if (isset($argv[1])) {
        $userid = intval($argv[1]);
    } else {
        die("Usage: php export_to_zip.php <userid>\n");
    }
} else {
    // Web usage
    $userid = intval($_GET['userid'] ?? $_POST['userid'] ?? 0);
}

if (!$userid) {
    die("Error: Invalid userid\n");
}

// Run the export
exportNotesToZip($userid);