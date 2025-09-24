#!/bin/bash

input_file="filelist.txt"
base_dir="/home/billing/iofreport/backend/processed"
source ./lftp.sh

while IFS= read -r seq; do
    # zero-pad sequence number to 6 digits (497 -> 000497)
    seq_padded=$(printf "%06d" "$seq")

    # find matching file(s) under base_dir
    file_path=$(find "$base_dir" -type f -name "*.$seq_padded.done" 2>/dev/null)

    if [[ -n "$file_path" ]]; then
        echo "Found file: $file_path"
        upload_file "$file_path"
    else
        echo "No file found for sequence: $seq"
    fi
done < "$input_file"

