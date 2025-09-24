#!/bin/bash

# Function to upload a file to FTPS server using lftp
upload_file() {
    local file="$1"

    # Remote server details
    local HOST="103.209.43.20"
    local PORT="990"
    local USER="sigma_vios"
    local PASS="usr_sigma3!2"
    local REMOTE_DIR="/"

    # Check if file exists
    if [[ ! -f "$file" ]]; then
        echo "Error: File '$file' does not exist."
        return 1
    fi

    # Extract filename and remote target name
    local filename="$(basename "$file")"
    local remote_tmp="$filename"
    local remote_final="${filename%.done}.txt"

    echo "Uploading '$file' to $HOST ..."
    lftp -u "$USER","$PASS" "ftps://$HOST:$PORT" <<EOF
        set ftp:passive-mode true
        set ssl:verify-certificate no
        set ftp:ssl-force true
        set ftp:ssl-protect-data true

        cd "$REMOTE_DIR"
        put "$file" -o "$remote_tmp"
        mv "$remote_tmp" "$remote_final"

        bye
EOF

    if [[ $? -eq 0 ]]; then
        echo "File uploaded and renamed to '$remote_final' on remote server."
    else
        echo "Error: Upload or rename failed."
        return 1
    fi
}
